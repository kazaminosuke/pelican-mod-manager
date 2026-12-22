<?php

namespace Kazaminosuke\ModManager\Support;

use App\Models\Server;
use Illuminate\Support\Collection;

final class EffectiveEggVariableValues
{
    /**
     * Match Panel's runtime value: absent server overrides inherit egg defaults.
     *
     * @param array<int, string> $names
     * @return Collection<string, string|null>
     */
    public static function read(Server $server, array $names): Collection
    {
        return $server->variables()
            ->whereIn('env_variable', $names)
            ->select('egg_variables.env_variable')
            ->selectRaw('COALESCE(server_variables.variable_value, egg_variables.default_value) AS effective_version')
            ->pluck('effective_version', 'env_variable');
    }
}
