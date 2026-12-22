<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Branch;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

abstract class TenantController
{
    protected function tenant(Request $request): Tenant
    {
        return $request->attributes->get('tenant');
    }

    /** الفروع التي يحق للمستخدم العمل عليها (الموظف المقيد بفرع لا يرى غيره). */
    protected function branchesFor(Request $request): Collection
    {
        $user = $request->user();

        return Branch::where('is_active', true)->orderBy('id')
            ->when($user->branch_id && ! $user->hasRole('owner', 'manager'), fn ($q) => $q->where('id', $user->branch_id))
            ->get();
    }

    protected function currentBranch(Request $request): Branch
    {
        $branches = $this->branchesFor($request);
        $branch = $branches->firstWhere('id', (int) $request->input('branch')) ?? $branches->first();
        abort_unless($branch !== null, 404, 'لا يوجد فرع متاح.');

        return $branch;
    }
}
