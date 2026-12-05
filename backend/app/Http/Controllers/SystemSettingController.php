<?php

namespace App\Http\Controllers;

use App\Models\SystemSetting;
use App\Support\Audit;
use App\Support\SalesPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class SystemSettingController extends Controller
{
    private function isAdminUser($user): bool
    {
        if (!$user) {
            return false;
        }
        // A login without an employee record is the Super Admin, except outlet POS logins.
        if (\App\Support\UserAccess::hasNoEmployeeAdminAccess($user)) {
            return true;
        }

        $user->loadMissing('roles');

        $roleNames = $user->roles
            ->pluck('name')
            ->push((string) ($user->role ?? ''))
            ->map(fn ($name) => strtolower(trim((string) $name)))
            ->filter();

        return $roleNames->contains(function ($roleName) {
            return str_contains($roleName, 'super admin')
                || str_contains($roleName, 'superadmin')
                || str_contains($roleName, 'administrator')
                || $roleName === 'admin';
        });
    }

    public function show(Request $request)
    {
        if (!$this->isAdminUser($request->user())) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $setting = SystemSetting::firstOrCreate(
            ['key' => 'system_enabled'],
            ['value' => '1']
        );

        $enabled = filter_var($setting->value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $enabled = $enabled ?? ($setting->value === '1');

        return response()->json([
            'system_enabled' => (bool) $enabled,
            'sales_max_discount_percent' => SalesPolicy::maxDiscountPercent(),
        ]);
    }

    /** Each field is optional, so the sign-in switch and the discount limit can be saved on their own. */
    public function update(Request $request)
    {
        if (!$this->isAdminUser($request->user())) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $data = $request->validate([
            'system_enabled' => 'required_without:sales_max_discount_percent|boolean',
            'sales_max_discount_percent' => 'required_without:system_enabled|numeric|min:0|max:100',
        ]);

        if (array_key_exists('system_enabled', $data)) {
            SystemSetting::updateOrCreate(
                ['key' => 'system_enabled'],
                ['value' => $data['system_enabled'] ? '1' : '0']
            );
        }

        if (array_key_exists('sales_max_discount_percent', $data)) {
            $before = SalesPolicy::maxDiscountPercent();
            $after = round((float) $data['sales_max_discount_percent'], 2);

            SystemSetting::updateOrCreate(
                ['key' => 'sales_max_discount_percent'],
                ['value' => (string) $after]
            );
            Cache::forget(SalesPolicy::CACHE_KEY);

            if ($before !== $after) {
                Audit::record(
                    'sales_discount_limit_changed',
                    'system_settings',
                    "Sales discount limit changed from {$before}% to {$after}%",
                    ['sales_max_discount_percent' => $before],
                    ['sales_max_discount_percent' => $after]
                );
            }
        }

        $enabled = SystemSetting::where('key', 'system_enabled')->value('value');

        return response()->json([
            'message' => 'System setting updated successfully.',
            'system_enabled' => $enabled === null || $enabled === '1',
            'sales_max_discount_percent' => SalesPolicy::maxDiscountPercent(),
        ]);
    }
}
