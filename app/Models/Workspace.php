<?php

namespace App\Models;

use App\Enums\WorkspaceRole;
use App\Services\CustomFieldService;
use App\Services\IssueTypeService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\URL;

#[Fillable(['name', 'slug', 'settings'])]
class Workspace extends Model
{
    /** Spec 7.0a defaults; sign_in_methods "all" means every method the install offers. */
    public const DEFAULT_SETTINGS = [
        'members_can_create_projects' => true, 'require_2fa' => false, 'agents_enabled' => true, 'mode_c_enabled' => true, 'sign_in_methods' => ['password', 'google', 'github'],
        // Step B: limits on one in-app agent run.
        'run_max_steps' => 15, 'run_token_budget' => 50000, 'run_timeout_seconds' => 180,
    ];

    /** E1: words a slug may not be, so /{slug} never shadows an app path. */
    public const RESERVED_SLUGS = [
        'login', 'logout', 'register', 'forgot-password', 'reset-password', 'verify-email', 'confirm-password',
        'two-factor-challenge', 'auth', 'profile', 'dashboard', 'projects', 'issues', 'comments', 'search',
        'settings', 'invitations', 'workspaces', 'api', 'mcp', 'docs', 'internal', 'up', 'build', 'storage', 'admin', 'new', 'support',
    ];

    /** 9-R2, 11-R3: every new workspace (sign-up, admin API, seeder, tests) starts with the catalog and the built-in issue types and their fields. */
    protected static function booted(): void
    {
        static::created(function (Workspace $workspace) {
            app(CustomFieldService::class)->seed($workspace);
            app(IssueTypeService::class)->seed($workspace);
        });
    }

    /** 6-D4: the logo's signed link (members of this workspace only, checked again on use), or null without one. */
    public function logoUrl(): ?string
    {
        return $this->logo_path ? URL::temporarySignedRoute('workspace.logo', now()->addMinutes((int) config('pm.attachment_link_minutes')), ['workspace' => $this->slug], absolute: false) : null;
    }

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'suspended_at' => 'datetime',
            'archived_at' => 'datetime',
            'deletion_scheduled_at' => 'datetime',
        ];
    }

    /** 5-D1: the active members. A deactivated person is left out, so every membership check refuses them. */
    public function members(): BelongsToMany
    {
        return $this->allMembers()->wherePivotNull('deactivated_at');
    }

    /** Active and deactivated members: Settings → Members, the audit log's people, deactivate and reactivate only. */
    public function allMembers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'workspace_user')->withPivot('role', 'last_active_at', 'deactivated_at')->withTimestamps();
    }

    /** Whether $email belongs to someone deactivated here (5-R14: invitations name Reactivate instead). */
    public function hasDeactivated(string $email): bool
    {
        return $this->allMembers()->wherePivotNotNull('deactivated_at')->where('email', strtolower(trim($email)))->exists();
    }

    public function owners(): BelongsToMany
    {
        return $this->members()->wherePivot('role', WorkspaceRole::Owner->value);
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function statuses(): HasMany
    {
        return $this->hasMany(Status::class);
    }

    public function issueTypes(): HasMany
    {
        return $this->hasMany(IssueType::class);
    }

    public function customFields(): HasMany
    {
        return $this->hasMany(CustomField::class);
    }

    public function entitlements(): HasMany
    {
        return $this->hasMany(WorkspaceEntitlement::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(WorkspaceInvitation::class);
    }

    public function setting(string $key): mixed
    {
        return ($this->settings ?? [])[$key] ?? self::DEFAULT_SETTINGS[$key] ?? null;
    }

    /** 3-R16: suspended (a notice) or archived (3-R17) workspaces take no writes from anyone. */
    public function isWritable(): bool
    {
        return ! $this->suspended_at && ! $this->archived_at;
    }

    /** active, suspended or archived (archived wins). */
    public function state(): string
    {
        return $this->archived_at ? 'archived' : ($this->suspended_at ? 'suspended' : 'active');
    }

    public function addMember(User $user, WorkspaceRole $role): void
    {
        $this->members()->syncWithoutDetaching([$user->id => ['role' => $role->value]]);
    }
}
