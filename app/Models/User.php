<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    // HasApiTokens: lets a user log in and get a token for the API
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role_id',
        'branch_id',
        'status',
        // is_super_admin is NOT here on purpose: it can only be set from the terminal
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'status' => 'boolean',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Permission keys of this user's role, e.g. ['sales.view', 'sales.create'].
     * Cached per role; Role::forgetPermissionCache() clears it when the role changes.
     */
    public function permissionKeys(): array
    {
        if (! $this->role_id) {
            return [];
        }

        return Role::cachedPermissionKeys($this->role_id);
    }

    /**
     * Can this user do "page.action"? Owner (super admin) can do everything,
     * a disabled user can do nothing.
     */
    public function hasPermission(string $key): bool
    {
        if ($this->is_super_admin) {
            return true;
        }

        if (! $this->status) {
            return false;
        }

        return in_array($key, $this->permissionKeys(), true);
    }

    /**
     * Of the given permission ids, the keys this user does NOT have.
     * Used so nobody can give a role (or a user) more than they have themselves.
     */
    public function permissionsNotHeld(array $permissionIds): array
    {
        if ($this->is_super_admin || empty($permissionIds)) {
            return [];
        }

        return Permission::whereIn('id', $permissionIds)
            ->whereNotIn('key', $this->permissionKeys())
            ->pluck('key')
            ->all();
    }

    /**
     * What the frontend gets after login and from /me.
     * The Owner gets every permission key, so the frontend needs only one check.
     */
    public function authData(): array
    {
        $this->loadMissing(['role:id,name,slug', 'branch:id,name']);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->is_super_admin ? 'Owner' : ($this->role->name ?? 'No role'),
            'role_id' => $this->role_id,
            'role_slug' => $this->is_super_admin ? Role::OWNER : $this->role?->slug,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->branch?->name,
            'is_super_admin' => $this->is_super_admin,
            'permissions' => $this->is_super_admin
                ? Permission::orderBy('sort_order')->pluck('key')->all()
                : $this->permissionKeys(),
        ];
    }
}
