<?php

namespace Kazaminosuke\ModManager\Support;

/** Projects Calcite's requested capabilities through its official trust policy. */
final class CalciteCapabilityReview
{
    private const GRANTED_ON_REQUEST = ['events', 'commands', 'world_write', 'player_admin', 'persistence', 'messaging', 'virtual', 'files', 'sqlite'];

    private const EXPLICIT_ONLY = ['session_op', 'action_audit', 'udp_listen', 'mine_from_origin', 'mining_observer', 'visibility_control', 'mine_as_player', 'protect_mining'];

    private const ELEVATED = ['registries', 'providers', 'dynamic_worlds', 'console', 'net_http', 'sockets',
        'raw_packets', 'auth', 'modded_clients', 'management_rpc', 'moderation', 'whole_world', 'data_folder', 'hold_tick', 'live', 'web'];

    /** @param list<string> $requested */
    public static function build(string $properties, string $capabilitiesToml, string $id, array $requested, string $variant): array
    {
        $settings = CalciteSettingsDocument::capabilities($capabilitiesToml, $id);
        $trusted = in_array($id, CalciteSettingsDocument::list($properties, 'trusted-plugins'), true);
        $wasmSetting = CalciteSettingsDocument::list($properties, 'wasm-plugins');
        $wasmListed = in_array($id, $wasmSetting, true);
        $wasm = $wasmListed || $variant === 'WASM Sandboxed';
        $strict = preg_match('/^\s*require-trusted-plugins\s*[=:]\s*true\s*$/mi', $properties) === 1;
        $granted = [];
        $denied = [];
        foreach (array_unique($requested) as $capability) {
            $allow = in_array($capability, $settings['grant'], true);
            $deny = in_array($capability, $settings['deny'], true);
            $basic = in_array($capability, self::GRANTED_ON_REQUEST, true);
            $explicit = in_array($capability, self::EXPLICIT_ONLY, true);
            $known = $basic || $explicit || in_array($capability, self::ELEVATED, true);
            $effective = $known && (!$strict ? !$deny : ($explicit ? $allow && !$deny : $trusted || $allow || ($basic && !$deny)));
            if ($effective) {
                $granted[] = $capability;
            } else {
                $denied[] = $capability;
            }
        }

        return compact('trusted', 'wasm', 'strict', 'granted', 'denied') + ['wasm_listed' => $wasmListed, 'wasm_wildcard' => in_array('*', $wasmSetting, true), 'requested' => array_values(array_unique($requested))];
    }
}
