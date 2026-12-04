<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class Role extends Model
{
    // Use these in code instead of comparing role names
    public const OWNER = 'owner';

    public const MANAGER = 'manager';

    public const SALESMAN = 'salesman';

    protected $fillable = [
        'name',
        'slug',
        'description',
        'is_system',
    ];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
        ];
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permission');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Permission keys of a role, read once and kept in the cache
     * (so every API call does not query the database again).
     */
    public static function cachedPermissionKeys(int $roleId): array
    {
        return Cache::rememberForever("rbac:role:{$roleId}", function () use ($roleId) {
            return Permission::query()
                ->join('role_permission', 'permissions.id', '=', 'role_permission.permission_id')
                ->where('role_permission.role_id', $roleId)
                ->pluck('permissions.key')
                ->all();
        });
    }

    /**
     * Call this after changing a role's permissions (or deleting the role).
     */
    public function forgetPermissionCache(): void
    {
        Cache::forget("rbac:role:{$this->id}");
    }
}
