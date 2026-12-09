<?php

namespace App\Http\Controllers;

use App\Models\DistributionInvoice;
use App\Models\DistributionReturn;
use App\Models\InventoryItem;
use App\Models\Load;
use App\Models\LoadItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class DistributionReturnController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = DistributionReturn::with([
            'customer:id,shop_name,customer_code',
            'invoice:id,invoice_number',
            'returnedItem:id,name,code,unit',
            'exchangeItem:id,name,code,unit',
        ]);

        $user = $request->user();

        if ($user) {
            $isAdmin = (!$user->employee_id) || $user->hasRole('Super Admin');

            if (!$isAdmin && $user->employee_id) {
                $routeIds = Load::where('sales_ref_id', $user->employee_id)
                    ->whereIn('status', ['pending', 'in_transit', 'delivered'])
                    ->pluck('route_id')
                    ->filter()
                    ->unique()
                    ->toArray();

                if (!empty($routeIds)) {
                    $query->whereHas('customer', function ($q) use ($routeIds) {
                        $q->whereIn('route_id', $routeIds);
                    });
                } else {
                    // No allocated routes for this sales ref - hide returns
                    $query->whereRaw('1 = 0');
                }
            }
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $returns = $query->orderByDesc('return_date')->orderByDesc('id')->paginate($request->get('per_page', 15));

        return response()->json([
            'success' => true,
            'data' => $returns,
            'message' => 'Distribution returns retrieved successfully',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'return_number' => 'required|string|max:60|unique:distribution_returns,return_number',
            'distribution_invoice_id' => 'nullable|exists:distribution_invoices,id',
            'load_id' => 'nullable|exists:loads,id',
            'customer_id' => 'required|exists:distribution_customers,id',
            'returned_inventory_item_id' => 'nullable|exists:inventory_items,id',
            'return_date' => 'required|date',
            'total_quantity' => 'required|numeric|min:0',
            'total_amount' => 'required|numeric|min:0',
            'settlement_type' => 'nullable|in:bill_deduction,cash_refund,item_exchange',
            'settlement_amount' => 'nullable|numeric|min:0',
            'exchange_inventory_item_id' => 'nullable|exists:inventory_items,id',
            'exchange_quantity' => 'nullable|numeric|min:0',
            'return_lines' => 'nullable|array',
            'return_lines.*.inventory_item_id' => 'nullable|exists:inventory_items,id',
            'return_lines.*.item_code' => 'required_with:return_lines|string|max:80',
            'return_lines.*.item_name' => 'nullable|string|max:255',
            'return_lines.*.quantity' => 'required_with:return_lines|numeric|min:0',
            'return_lines.*.unit_price' => 'nullable|numeric|min:0',
            'return_lines.*.amount' => 'nullable|numeric|min:0',
            'return_lines.*.is_damaged' => 'nullable|boolean',
            // true: put back on the load to sell again; false: recorded as returned, not for sale.
            // Left out, it follows is_damaged (not damaged = back to the load), as before.
            'return_lines.*.add_to_load' => 'nullable|boolean',
            // The invoice form already took this return off the bill (it is in the invoice discount), so
            // saving the return must not take it off again. Rejecting or deleting it still adds it back.
            'invoice_already_adjusted' => 'nullable|boolean',
            'reason' => 'nullable|string|max:255',
            'status' => 'nullable|in:pending,approved,rejected',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $payload = $validator->validated();

        $distributionReturn = DB::transaction(function () use ($payload) {
            $returnsHasLoadId = Schema::hasColumn('distribution_returns', 'load_id');
            $settlementType = $payload['settlement_type'] ?? 'bill_deduction';
            $settlementAmount = (float) ($payload['settlement_amount'] ?? $payload['total_amount'] ?? 0);

            $loadId = null;
            if (!empty($payload['distribution_invoice_id'])) {
                $invoice = DistributionInvoice::find($payload['distribution_invoice_id']);
                if ($invoice) {
                    $loadId = $invoice->load_id;
                }
            }

            if (!$loadId && !empty($payload['load_id'])) {
                $loadId = $payload['load_id'];
            }

            $returnData = [
                'return_number' => $payload['return_number'],
                'distribution_invoice_id' => $payload['distribution_invoice_id'] ?? null,
                'customer_id' => $payload['customer_id'],
                'returned_inventory_item_id' => $payload['returned_inventory_item_id'] ?? null,
                'return_date' => $payload['return_date'],
                'total_quantity' => $payload['total_quantity'],
                'total_amount' => $payload['total_amount'],
                'settlement_type' => $settlementType,
                'settlement_amount' => $settlementAmount,
                'exchange_inventory_item_id' => $payload['exchange_inventory_item_id'] ?? null,
                'exchange_quantity' => (float) ($payload['exchange_quantity'] ?? 0),
                'reason' => $payload['reason'] ?? null,
                'status' => $payload['status'] ?? 'pending',
                'notes' => $payload['notes'] ?? null,
            ];

            if ($returnsHasLoadId) {
                $returnData['load_id'] = $loadId;
            }

            $distributionReturn = DistributionReturn::create($returnData);
            $isActive = ($returnData['status'] ?? 'pending') !== 'rejected';

            // Returned goods go back into stock only when the line is marked "add to load" (see restockPlan).
            // They used to be added to the warehouse as well, which counted them twice once the load was
            // completed (its balance goes to the warehouse), and also put damaged goods back on sale.
            $plan = $this->restockPlan($payload, $settlementType);
            if (Schema::hasColumn('distribution_returns', 'stock_movements')) {
                $distributionReturn->stock_movements = $isActive ? $this->applyRestock($plan, $loadId) : $plan;
                $distributionReturn->save();
            } elseif ($isActive) {
                $this->applyRestock($plan, $loadId);
            }

            if ($settlementType === 'item_exchange' && !empty($payload['exchange_inventory_item_id']) && (float) ($payload['exchange_quantity'] ?? 0) > 0) {
                $exchangeItem = InventoryItem::query()->lockForUpdate()->find($payload['exchange_inventory_item_id']);
                if ($exchangeItem) {
                    $exchangeQty = (float) ($payload['exchange_quantity'] ?? 0);
                    \App\Support\StockShortage::check((int) $exchangeItem->id, (string) $exchangeItem->name, $exchangeQty, (float) $exchangeItem->current_stock, 'return exchange');
                    $exchangeItem->current_stock = max(0, (float) $exchangeItem->current_stock - $exchangeQty);
                    $exchangeItem->save();
                }
            }

            if ($isActive && !empty($payload['distribution_invoice_id']) && empty($payload['invoice_already_adjusted'])) {
                $this->applyToInvoice((int) $payload['distribution_invoice_id'], $settlementType, $settlementAmount, 1);
            }

            return $distributionReturn;
        });

        return response()->json([
            'success' => true,
            'data' => $distributionReturn->load([
                'customer:id,shop_name,customer_code',
                'invoice:id,invoice_number',
                'returnedItem:id,name,code,unit',
                'exchangeItem:id,name,code,unit',
            ]),
            'message' => 'Distribution return recorded successfully',
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        $distributionReturn = DistributionReturn::with([
            'customer:id,shop_name,customer_code',
            'invoice:id,invoice_number',
            'returnedItem:id,name,code,unit',
            'exchangeItem:id,name,code,unit',
        ])->find($id);

        if (!$distributionReturn) {
            return response()->json([
                'success' => false,
                'message' => 'Distribution return not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $distributionReturn,
            'message' => 'Distribution return retrieved successfully',
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $distributionReturn = DistributionReturn::find($id);

        if (!$distributionReturn) {
            return response()->json([
                'success' => false,
                'message' => 'Distribution return not found',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'return_date' => 'required|date',
            'reason' => 'nullable|string|max:255',
            'status' => 'nullable|in:pending,approved,rejected',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        try {
            DB::transaction(function () use ($distributionReturn, $validated) {
                $wasActive = $distributionReturn->status !== 'rejected';
                $distributionReturn->update($validated);
                $isActive = $distributionReturn->status !== 'rejected';
                if ($wasActive === $isActive) {
                    return;
                }
                if ($distributionReturn->distribution_invoice_id) {
                    $this->applyToInvoice((int) $distributionReturn->distribution_invoice_id, (string) $distributionReturn->settlement_type, (float) $distributionReturn->settlement_amount, $isActive ? 1 : -1);
                }
                // Rejecting takes the restocked goods back out; approving a rejected return puts them back.
                if (is_array($distributionReturn->stock_movements)) {
                    $distributionReturn->stock_movements = $isActive
                        ? $this->applyRestock($distributionReturn->stock_movements, $distributionReturn->load_id ? (int) $distributionReturn->load_id : null)
                        : $this->reverseRestock($distributionReturn->stock_movements, (string) $distributionReturn->return_number);
                    $distributionReturn->save();
                }
            });
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'data' => $distributionReturn->load([
                'customer:id,shop_name,customer_code',
                'invoice:id,invoice_number',
                'returnedItem:id,name,code,unit',
                'exchangeItem:id,name,code,unit',
            ]),
            'message' => 'Distribution return updated successfully',
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $distributionReturn = DistributionReturn::find($id);

        if (!$distributionReturn) {
            return response()->json([
                'success' => false,
                'message' => 'Distribution return not found',
            ], 404);
        }

        try {
            DB::transaction(function () use ($distributionReturn) {
                if ($distributionReturn->status !== 'rejected') {
                    if ($distributionReturn->distribution_invoice_id) {
                        $this->applyToInvoice((int) $distributionReturn->distribution_invoice_id, (string) $distributionReturn->settlement_type, (float) $distributionReturn->settlement_amount, -1);
                    }
                    if (is_array($distributionReturn->stock_movements)) {
                        $this->reverseRestock($distributionReturn->stock_movements, (string) $distributionReturn->return_number);
                    }
                }
                $distributionReturn->delete();
            });
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Distribution return deleted successfully',
        ]);
    }

    /**
     * A return changes what the customer owes on the invoice. $direction 1 applies it, -1 undoes it.
     *  - bill_deduction: the goods come back and the bill goes down (total reduced).
     *  - cash_refund: the goods come back (total reduced) AND cash goes back (paid reduced), so the
     *    balance owed stays the same. It used to reduce only the paid amount, which made the customer
     *    look as if they owed the refunded money.
     *  - item_exchange: goods for goods; the bill doesn't change.
     */
    private function applyToInvoice(int $invoiceId, string $settlementType, float $amount, int $direction): void
    {
        $invoice = DistributionInvoice::query()->lockForUpdate()->find($invoiceId);
        if (!$invoice || $amount <= 0 || !in_array($settlementType, ['bill_deduction', 'cash_refund'], true)) {
            return;
        }

        $invoice->total = max(0, round((float) $invoice->total - $direction * $amount, 2));
        if ($settlementType === 'cash_refund') {
            $invoice->paid_amount = max(0, round((float) $invoice->paid_amount - $direction * $amount, 2));
        }

        if ((float) $invoice->total <= 0 || (float) $invoice->paid_amount >= (float) $invoice->total) {
            $invoice->status = 'paid';
        } elseif ((float) $invoice->paid_amount > 0) {
            $invoice->status = 'partial';
        } else {
            $invoice->status = 'pending';
        }
        $invoice->save();
    }

    /**
     * The lines to put back into stock: only those marked "add to load". Lines marked "return only
     * (not for sale)" are still counted as returned (the notes and the load summary carry them) but
     * never touch stock. Each planned line has applied = false until applyRestock moves it.
     *
     * @return array<int, array<string, mixed>>
     */
    private function restockPlan(array $payload, string $settlementType): array
    {
        $entries = $this->resolveReturnLineEntries($payload);

        // Old single-item form: no lines, only the returned item. Exchanges went back on the load.
        if (empty($entries) && !empty($payload['returned_inventory_item_id']) && (float) ($payload['total_quantity'] ?? 0) > 0) {
            $item = InventoryItem::find($payload['returned_inventory_item_id']);
            if ($item) {
                $entries[] = [
                    'inventory_item_id' => (int) $item->id,
                    'item_code' => (string) ($item->code ?? ''),
                    'item_name' => (string) ($item->name ?? ''),
                    'quantity' => (float) $payload['total_quantity'],
                    'unit_price' => (float) ($payload['total_amount'] ?? 0) / (float) $payload['total_quantity'],
                    'add_to_load' => $settlementType === 'item_exchange',
                ];
            }
        }

        $plan = [];
        foreach ($entries as $entry) {
            $addToLoad = array_key_exists('add_to_load', $entry) && $entry['add_to_load'] !== null
                ? filter_var($entry['add_to_load'], FILTER_VALIDATE_BOOLEAN)
                : !filter_var($entry['is_damaged'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $code = trim((string) ($entry['item_code'] ?? ''));
            $qty = round((float) ($entry['quantity'] ?? 0), 2);
            if (!$addToLoad || $code === '' || $qty <= 0) {
                continue;
            }

            $plan[] = [
                'inventory_item_id' => !empty($entry['inventory_item_id']) ? (int) $entry['inventory_item_id'] : null,
                'item_code' => $code,
                'item_name' => trim((string) ($entry['item_name'] ?? '')) ?: $code,
                'quantity' => $qty,
                'unit_price' => max(0, round((float) ($entry['unit_price'] ?? 0), 2)),
                'target' => null,
                'load_item_id' => null,
                'applied' => false,
            ];
        }

        return $plan;
    }

    /**
     * Puts the planned lines back into stock: onto the load while it is still out (so the ref can sell
     * them again), otherwise (no load, or the load is already completed) into the main store, which is
     * where a completed load's balance goes. Returns the lines with where each one went.
     */
    private function applyRestock(array $plan, ?int $loadId): array
    {
        $load = $loadId ? Load::query()->lockForUpdate()->find($loadId) : null;
        $loadOpen = $load && !in_array((string) $load->status, ['delivered', 'cancelled'], true);

        foreach ($plan as $i => $line) {
            if (!empty($line['applied'])) {
                continue;
            }
            $qty = (float) $line['quantity'];

            if ($loadOpen) {
                $loadItem = LoadItem::query()->where('load_id', $load->id)->where('product_code', $line['item_code'])->lockForUpdate()->first();
                if ($loadItem) {
                    $loadItem->qty = round((float) $loadItem->qty + $qty, 2);
                    $loadItem->save();
                } else {
                    $loadItem = LoadItem::create([
                        'load_id' => $load->id,
                        'product_code' => $line['item_code'],
                        'name' => $line['item_name'],
                        'type' => 'finished_product',
                        'out_price' => $line['unit_price'],
                        'sell_price' => $line['unit_price'],
                        'qty' => $qty,
                        // Not part of the original load: shows as Return, not as Loaded.
                        'loaded_qty' => 0,
                    ]);
                }
                $plan[$i] = array_merge($line, ['target' => 'load', 'load_item_id' => $loadItem->id, 'applied' => true]);
                continue;
            }

            $inventory = $this->findInventory($line);
            if (!$inventory) {
                // Nothing in the main store to put it on; leave it unapplied rather than guess.
                continue;
            }
            $inventory->current_stock = round((float) $inventory->current_stock + $qty, 2);
            $inventory->save();
            $plan[$i] = array_merge($line, ['target' => 'warehouse', 'inventory_item_id' => $inventory->id, 'applied' => true]);
        }

        return $plan;
    }

    /**
     * Takes restocked goods back out (return deleted or rejected). Refuses when they have already been
     * sold again, so stock never goes below zero; the user must first undo that sale.
     */
    private function reverseRestock(array $movements, string $returnNumber): array
    {
        foreach ($movements as $i => $line) {
            if (empty($line['applied'])) {
                continue;
            }
            $qty = (float) $line['quantity'];
            $name = (string) ($line['item_name'] ?? $line['item_code'] ?? 'item');

            $loadItem = null;
            if (($line['target'] ?? null) === 'load' && !empty($line['load_item_id'])) {
                $loadItem = LoadItem::query()->lockForUpdate()->find($line['load_item_id']);
                $load = $loadItem ? Load::find($loadItem->load_id) : null;
                // A completed load has moved its balance to the main store: take it back from there.
                if ($load && in_array((string) $load->status, ['delivered', 'cancelled'], true)) {
                    $loadItem = null;
                    $line['target'] = 'warehouse';
                }
            }

            if ($loadItem) {
                if ((float) $loadItem->qty + 0.0001 < $qty) {
                    throw new \RuntimeException("Can't undo return {$returnNumber}: only " . number_format((float) $loadItem->qty, 2) . " of {$name} is left on the load, but the return added " . number_format($qty, 2) . '. Some were sold again.');
                }
                $loadItem->qty = round((float) $loadItem->qty - $qty, 2);
                $loadItem->save();
            } else {
                $inventory = $this->findInventory($line);
                if (!$inventory || (float) $inventory->current_stock + 0.0001 < $qty) {
                    throw new \RuntimeException("Can't undo return {$returnNumber}: the main store has only " . number_format((float) ($inventory->current_stock ?? 0), 2) . " of {$name}, but the return added " . number_format($qty, 2) . '.');
                }
                $inventory->current_stock = round((float) $inventory->current_stock - $qty, 2);
                $inventory->save();
            }

            $movements[$i] = array_merge($line, ['applied' => false]);
        }

        return $movements;
    }

    private function findInventory(array $line): ?InventoryItem
    {
        if (!empty($line['inventory_item_id'])) {
            $item = InventoryItem::query()->lockForUpdate()->find($line['inventory_item_id']);
            if ($item) {
                return $item;
            }
        }

        return InventoryItem::query()->where('code', $line['item_code'])->lockForUpdate()->first();
    }

    private function resolveReturnLineEntries(array $payload): array
    {
        if (!empty($payload['return_lines']) && is_array($payload['return_lines'])) {
            return $payload['return_lines'];
        }

        $notes = (string) ($payload['notes'] ?? '');
        if ($notes === '') {
            return [];
        }

        $entries = [];
        $lines = preg_split('/\r\n|\r|\n/', $notes) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim((string) $line);
            if (!str_starts_with($trimmed, '- ')) {
                continue;
            }

            if (!preg_match('/^-\s*([0-9]+(?:\.[0-9]+)?)\s*x\s*(.*?)\s*\(([^)]+)\)\s*@\s*([0-9]+(?:\.[0-9]+)?)/', $trimmed, $matches)) {
                continue;
            }

            $entries[] = [
                'quantity' => (float) ($matches[1] ?? 0),
                'item_name' => trim((string) ($matches[2] ?? '')),
                'item_code' => trim((string) ($matches[3] ?? '')),
                'unit_price' => (float) ($matches[4] ?? 0),
            ];
        }

        return $entries;
    }
}
