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

    /**
     * يقيد الاستعلام بفرع المستخدم. قاعدة البيانات تفرض القيد نفسه (RLS)،
     * وهذا الشرط طبقة ثانية ظاهرة في الكود.
     */
    protected function scoped(Request $request, mixed $query, string $column = 'branch_id'): mixed
    {
        $scope = $request->user()->branchScope();

        return $scope === null ? $query : $query->where($column, $scope);
    }

    /** الفروع التي يحق للمستخدم العمل عليها. المالك وحده يرى الجميع بلا قيد. */
    protected function branchesFor(Request $request): Collection
    {
        return $this->scoped($request, Branch::where('is_active', true)->orderBy('id'), 'id')->get();
    }

    /** فرع مطلوب خارج صلاحية المستخدم يُرفض، ولا يُستبدل بصمت. */
    protected function currentBranch(Request $request): Branch
    {
        $branches = $this->branchesFor($request);
        $branch = $request->filled('branch')
            ? $branches->firstWhere('id', (int) $request->input('branch'))
            : $branches->first();
        abort_unless($branch !== null, 404, 'لا يوجد فرع متاح.');

        return $branch;
    }
}
