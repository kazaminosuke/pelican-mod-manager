<?php

namespace Kazaminosuke\ModManager\Support;

use App\Enums\SubuserPermission;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use Illuminate\Container\Container;
use Kazaminosuke\ModManager\Enums\ProjectOperation;

final class ProjectOperationAuthorizer
{
    public function __construct(
        private readonly ?ServerModManagerSettings $settings = null,
    ) {}

    public function allowsEggProfileEdit(?User $user, Server $server): bool
    {
        if ($user === null || $this->isDemo()) {
            return false;
        }

        if ($user->isRootAdmin()) {
            return true;
        }

        if ($this->allowsRoleAbility($user, $server, ProjectOperation::Update)
            || $this->allowsRoleAbility($user, $server, ProjectOperation::Install)) {
            return true;
        }

        if (!$this->settings()->allowsEggProfileEdit($server)) {
            return false;
        }

        return $user->can(SubuserPermission::StartupUpdate, $server);
    }

    public function allows(?User $user, Server $server, ProjectOperation $operation): bool
    {
        if ($user === null || $this->isDemo()) {
            return false;
        }

        // Do not use User::isAdmin(): Pelican reports true for any user with
        // any admin-role permission, which would bypass this operation-level
        // role control. Root Admin is the platform's unconditional admin.
        if ($user->isRootAdmin()) {
            return true;
        }

        if ($operation === ProjectOperation::Scan) {
            return $this->allowsScan($user, $server);
        }

        if ($this->allowsRoleAbility($user, $server, $operation)) {
            return true;
        }

        if (!$this->settings()->allowsProjectOperation($server, $operation)) {
            return false;
        }

        foreach ($operation->requiredFilePermissions() as $permission) {
            if (!$user->can($permission, $server)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Scan is not gated by allow_user_project_* toggles. Those flags control
     * install/update/delete. Listing, hashing, and metadata writes follow
     * Panel file permissions, or any minecraftModManager role ability.
     */
    private function allowsScan(User $user, Server $server): bool
    {
        foreach ([ProjectOperation::Install, ProjectOperation::Update, ProjectOperation::Delete] as $operation) {
            if ($this->allowsRoleAbility($user, $server, $operation)) {
                return true;
            }
        }

        foreach (ProjectOperation::Scan->requiredFilePermissions() as $permission) {
            if (!$user->can($permission, $server)) {
                return false;
            }
        }

        return true;
    }

    private function allowsRoleAbility(User $user, Server $server, ProjectOperation $operation): bool
    {
        if (!$user->can($operation->roleAbility())) {
            return false;
        }

        // Like Panel's ServerPolicy, admin role abilities are limited to the
        // nodes the actor may target. The separate owner/subuser permission
        // fallback below remains governed by Panel's native file permissions.
        $node = $server->node;

        return $node instanceof Node && $user->canTarget($node);
    }

    private function isDemo(): bool
    {
        // Scans also write tracker metadata, so all of these operations have
        // to observe the same read-only demo policy as Panel's own actions.
        return Container::getInstance()->bound('config') && (bool) config('panel.demo', false);
    }

    private function settings(): ServerModManagerSettings
    {
        return $this->settings ?? app(ServerModManagerSettings::class);
    }
}
