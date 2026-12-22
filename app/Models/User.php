<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = ['password' => 'hashed', 'is_active' => 'boolean', 'branch_id' => 'integer', 'session_version' => 'integer', 'last_login_at' => 'datetime'];

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    /**
     * الفرع الذي يُحصر فيه المستخدم: null = كل الفروع، 0 = لا فرع.
     * المالك وحده غير مقيد دائمًا، والمدير بلا فرع لا يصل إلى أي فرع.
     */
    public function branchScope(): ?int
    {
        return match ($this->role) {
            'owner' => null,
            'manager' => $this->branch_id ?? 0,
            default => $this->branch_id,
        };
    }

    public function home(): string
    {
        return match ($this->role) {
            'kitchen' => route('app.kitchen'),
            'cashier' => route('app.orders'),
            default => route('app.dashboard'),
        };
    }
}
