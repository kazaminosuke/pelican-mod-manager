# Minecraft Mod Manager

*[日本語](README.ja.md)*

A [Pelican Panel](https://pelican.dev) plugin that lets you search, install, update, and manage Minecraft mods, plugins, datapacks, and resource packs from **Modrinth, CurseForge, Hangar, Spigot, and GitHub Releases** directly in the server panel.

## Screenshots

<p align="center">
  <img src="docs/screenshots/catalog-plugin.png" width="49%" alt="Catalog">
  <img src="docs/screenshots/installed-mod.png" width="49%" alt="Installed Projects">
</p>

## Supported sources

| Source | API key | Search | Hash matching | Project types |
|---|---|---|---|---|
| [Modrinth](https://modrinth.com) | Not required | ✅ | ✅ (`sha512`) | Mod, Plugin, Datapack, Resource Pack |
| [CurseForge](https://www.curseforge.com/minecraft) | **Required** | ✅ | ✅ (`murmur2`) | Mod, Plugin, Datapack, Resource Pack |
| [Hangar](https://hangar.papermc.io) | Not required | ✅ | ✅ (`sha256`) | Plugin |
| [Spigot](https://www.spigotmc.org) | Not required | ✅ | Local SHA-256 index after a high-confidence identify (`plugin.yml` / `paper-plugin.yml`; Spigot has no complete hash reverse lookup) | Plugin |
| [Calcite Store](https://calcitemc.com/plugins) | Not required | ✅ | ✅ (`sha256`) | Plugin on Calcite |
| [GitHub Releases](https://github.com) | Optional, recommended | ❌ (tracks one `owner/repo` at a time) | ❌ | Mod, Plugin |

Each server has its own **Mod Manager usage settings** under Admin → Server → Edit → Mod Manager. Modrinth, CurseForge, Hangar, and Spigot are enabled by default (CurseForge still requires its API key); GitHub Releases is disabled by default and must be enabled there. The source switches are independent of the egg and apply on top of each provider's supported project types.
GitHub Releases works without a token, but its unauthenticated rate limit (60 requests/hour) is scarce enough that configuring one is recommended for direct repository tracking. GitHub Releases has no catalog cache-warming path.

Resource Packs have their own page and are enabled per server in the same usage settings. They are
available from Modrinth and CurseForge. Installing one does not download an archive into the
server's `resourcepacks/` directory: the provider's direct URL and SHA-1 are written to
`server.properties` as `resource-pack` and `resource-pack-sha1`.

### Calcite

Import the official Calcite Egg for Pelican and let Wings install the server. The Plugins page reads the installed build and filters the official Store by Minecraft
protocol, plugin API, and node platform. The Panel needs PHP's Sodium extension to verify the
signed Store catalog. Mod Manager checks the bundle downloaded by Wings against the
catalog's SHA-256 before activation. [Calcite hosting guide](https://calcitemc.com/docs/docker)

The catalog supports prebuilt WASM, Safe Native Calx, and Trusted Native `.calcite` bundles.
Mod Manager resolves hard dependencies from the signed Store and installs them before their
dependents. It rejects conflicts, cycles, and removal of required plugins. Use the file manager
to inspect manually installed plugins that cannot be matched to the signed Store.

The Filament confirmation shows dependency changes, Trusted Native code, execution class changes,
and newly requested capabilities. **Calcite permissions** on an installed plugin shows requested and
effective capabilities from the saved configuration. Confirm there to change trust, force WASM, or
explicitly grant or deny capabilities. Use the file manager for settings whose format cannot be
edited safely by the form. Restart the server to apply changes.
[Calcite plugin installation](https://github.com/ellipog/calcite/blob/main/docs/guide/installing-plugins.md)
[Calcite capabilities](https://github.com/ellipog/calcite/blob/main/docs/plugins/capabilities-and-budgets.md)

## Requirements

- Pelican Panel v1.0.0 (Laravel 13, Filament 5.12)
- PHP 8.4 or 8.5
- A request-isolated HTTP runtime such as PHP-FPM. Laravel Octane and other
  long-lived HTTP workers are not currently supported.
- **Pelican scheduler.** Installed-file scans, bulk updates, and cache warming
  never run inside a Livewire request. They persist JSON payloads and are
  processed by the Panel's existing short-lived `php artisan schedule:run`
  cron (`mod-manager:process-jobs`). That process already boots the current
  Plugin from disk, so Laravel's `queue:work` is not used for this Plugin and
  Plugin updates do not require `queue:restart`.

  If pending work cannot be persisted, the plugin shows a configuration warning
  instead of blocking the browser request.

## Installation

`0.2.0-pre.4` is prepared for the prerelease channel. After automatic publication, its ZIP
is available from the [GitHub Releases page](https://github.com/kazaminosuke/pelican-mod-manager/releases).
The direct URL below and Panel updates continue to use the stable channel. The changelog
records the prerelease verification scope and known limits.

**Option 1: Direct URL** - paste this into the Pelican Panel plugin installer:

```txt
https://github.com/kazaminosuke/pelican-mod-manager/releases/latest/download/pelican-mod-manager.zip
```

**Option 2: Upload ZIP** - download the latest ZIP from the [Releases](https://github.com/kazaminosuke/pelican-mod-manager/releases) page and upload it in the plugin installer.

## Egg configuration

Egg `features`/`tags` still participate in **type and loader detection**. For an explicit type, add one of these features:

- `mod_manager` - manages `mods/`
- `plugin_manager` - manages `plugins/`
- `datapack_manager` - manages `world/datapacks/` (can be combined with either of the above)

Also add the `minecraft` **tag**, plus a loader tag so version/loader-specific filtering works: `paper`, `purpur`, `folia`, `spigot`, `bukkit`, `fabric`, `quilt`, `forge`, `neoforge`, `sponge`, `velocity`, `waterfall`, or `bungeecord`.

To enable a source, use the server's **Mod Manager usage settings**. Turn on the GitHub Releases source there to show the **Track GitHub Repository** action; GitHub Releases has no browseable catalog, so enter an `owner/repo` in that action to track its latest release. `curseforge_disabled`, `hangar_disabled`, and `github_releases` in egg features/tags do not enable or disable sources.

Resource Pack availability is controlled by its own per-server type switch; it is not inferred from
egg features or tags. Egg detection continues to determine only Mod/Plugin type and loader data.

**Automatic egg detection** (see [How it works](#how-it-works)) means most official Minecraft eggs don't need the type or loader fields set manually - explicit `features`/`tags` still win for type/loader detection when present. Source availability is always taken from the server settings above.
One consequence: datapack management now **defaults to on** for any recognized Java server egg (mod/plugin/hybrid/vanilla/modpack), even without a `datapack_manager` feature. Add `datapack_manager_disabled` to an egg's features to opt back out, or set `MOD_MANAGER_EGG_AUTODETECT=false` to fully restore the pre-autodetect behaviour where `datapack_manager` must be explicit.

## Settings

The plugin settings screen (panel admin → Plugins) has these fields, each backed by a global `.env`
key unless noted otherwise:

The per-server Admin → Server → Edit → Mod Manager tab separately controls each project-type page and
each source. These settings are server-specific; GitHub Releases defaults to off, while Modrinth,
CurseForge, Hangar, and Spigot default to on. CurseForge is still hidden until its global API key is configured.

| Field | `.env` key |
|---|---|
| Latest Minecraft version | `MOD_MANAGER_LATEST_MINECRAFT_VERSION` |
| Mod navigation sort order | `MOD_MANAGER_MOD_NAV_SORT` |
| Plugin navigation sort order | `MOD_MANAGER_PLUGIN_NAV_SORT` |
| Datapack navigation sort order | `MOD_MANAGER_DATAPACK_NAV_SORT` |
| Resource Pack navigation sort order | `MOD_MANAGER_RESOURCEPACK_NAV_SORT` |
| CurseForge API key | `MOD_MANAGER_CURSEFORGE_API_KEY` |
| GitHub token | `MOD_MANAGER_GITHUB_TOKEN` |
| Allow non-admins to edit egg profiles | `MOD_MANAGER_ALLOW_USER_EGG_PROFILE_EDIT` (default off) |
| Allow server users to install projects | `MOD_MANAGER_ALLOW_USER_PROJECT_INSTALL` (default off) |
| Allow server users to update projects, including bulk update | `MOD_MANAGER_ALLOW_USER_PROJECT_UPDATE` (default off) |
| Allow server users to remove projects | `MOD_MANAGER_ALLOW_USER_PROJECT_DELETE` (default off) |

"Latest Minecraft version" is the fallback used when a server has no `MINECRAFT_VERSION`/`MC_VERSION`
startup variable of its own. "Allow non-admins to edit egg profiles" only extends editing to users who
can already manage the server in question (owners, admins, or subusers with the `startup.update`
permission) - it never opens the form to every user; see
[`docs/architecture.md`](docs/architecture.md) for the full permission logic. **Note:** this
permission logic currently has no automated test coverage - it has been verified by manual testing
only; re-verify by hand after touching it.

Project writes are separately protected. Root Admins are always allowed; an administrator can also
grant a Role the **Minecraft Mod Manager: Create**, **Update**, or **Delete** permission for one
operation at a time. The three toggles above are off by default. Enabling one additionally permits
ordinary server users who have the matching native file permission: `FileCreate` for installation,
both `FileCreate` and `FileDelete` for an update (including bulk update), or `FileDelete` for
removal. The UI and its Livewire actions enforce the same decision; see
[`docs/architecture.md`](docs/architecture.md).

The same screen also has an **Egg profiles** action for manually setting a project type, loader, MC
version, and datapack support on eggs that automatic detection couldn't resolve.

The same screen has a **Clear cache** action, which behaves differently by scope:

- **All servers** - clears every server's tracked-file metadata and the shared caches, but does
  **not** force an immediate re-scan; each server re-scans lazily the next time its applicable
  Mod/Plugin/Datapack Catalog or Installed view is opened.
- **A single server** - clears that server's metadata and immediately starts a forced re-scan
  (processed by Pelican's scheduler - see [Requirements](#requirements)).

## How it works

- **Local metadata index** (`.pelican-mod-manager.json` on each server) tracks which installed
  file maps to which upstream project.
- **Resource Pack state** (`.pelican-mod-manager-resource-pack.json`) stores the active provider
  version, direct URL, and SHA-1 used by `server.properties`; it is separate from the existing
  Mod/Plugin/Datapack metadata index.
- **Incremental hash scanning** re-hashes a file only when its size/modified-time signature has
  changed, instead of every file on every scan. Spigot plugin JARs that no upstream hash API can
  reverse-lookup are then identified from `plugin.yml` / `paper-plugin.yml` only when the match is
  unique; the SHA-256 mapping is stored locally for later scans. Ambiguous or premium-only files
  stay visible as untracked instead of being guessed or downloaded behind a paywall.
- **Installed-state caching** reuses the per-server/project-type scan result for the Installed
  count and the generation-scoped metadata index for Catalog row state. A cold Catalog view starts
  one background scan; operation state and a lease coalesce concurrent requests.
- **Background jobs and status badges** handle scans and bulk updates without blocking the UI:
  scans show progress and a brief completion outcome only while the Installed tab is open, while
  bulk-update progress remains inline.
- **A stale-while-revalidate cache** sits in front of every upstream API call, with a freshness
  policy per data type, plus **scheduled warm jobs** that pre-populate it for the loader/Minecraft
  version/project-type combinations actually in use, throttled separately from user traffic.
- **Conditional deferred loading** skips the extra loading round trip entirely when a view's data
  is already cached.
- **Automatic egg detection** recognizes the panel's official Minecraft eggs (and their
  Pterodactyl-ecosystem equivalents) without manual egg editing. Explicit `features`/`tags` still win
  for type and loader detection, while source visibility comes only from the server's Mod Manager
  usage settings. An egg it can't fully place shows a short setup prompt instead of nothing. Set
  `MOD_MANAGER_EGG_AUTODETECT=false` to disable automatic detection.

See [`docs/architecture.md`](docs/architecture.md) for the full design behind each of these,
including the detection order and how to configure an egg manually.

## Troubleshooting

- **"Background operations could not be started" warning** - see [Requirements](#requirements).
- **A row shows "Not tracked"** - a file exists in the mod/plugin/datapack folder that isn't (yet)
  recorded in the metadata index. Use the Rescan action.
- **The CurseForge tab is not shown** - configure a CurseForge API key in [Settings](#settings), and
  enable CurseForge in that server's Admin → Server → Edit → Mod Manager usage settings.
- **Catalog data looks stale** - use the settings screen's Clear cache action; see above for the
  all-servers/single-server difference.

## Repository

<https://github.com/kazaminosuke/pelican-mod-manager>

## Credits & acknowledgements

- Current maintainer: **kazaminosuke**
- Original project / contributors: **Boy132**, **H1ghSyst3m**, and **Yonn**
- Calcite team for the official Pelican Egg and the signed plugin directory format. [Calcite upstream](https://github.com/ellipog/calcite)
- UI implementation research/reference:
  [JoanFo1456/resources](https://github.com/JoanFo1456/resources) (GPL-3.0). Its Catalog UI and
  Filament structure were reviewed as a reference; no code was copied from that repository.

## Fork lineage & license

This repository is a fork of
[H1ghSyst3m/plugins](https://github.com/H1ghSyst3m/plugins/tree/featcomplete-mod-plugin-management),
which forks [pelican-dev/plugins](https://github.com/pelican-dev/plugins).

Licensed under the GNU General Public License v3.0 (GPL-3.0) - see [`LICENSE`](LICENSE).

## For developers

- [`docs/architecture.md`](docs/architecture.md) - cache layers, metadata format, and how to add a
  new source.
- [Issues](https://github.com/kazaminosuke/pelican-mod-manager/issues) /
  [Pull requests](https://github.com/kazaminosuke/pelican-mod-manager/pulls)
