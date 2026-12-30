# PR #2 CachyOS 実機検証（2026-12-28）

[PR #2](https://github.com/kazaminosuke/pelican-mod-manager/pull/2) の開始時点は
`da3d696`。その時点で `origin/main` の `966525b` を取り込んでいた。
既存 PR のレビューではカタログの検索から版選択、個別操作と一括更新、実ファイルの
再照合、Modpack のプレビュー・バックアップ・適用を追った。

- **Installed スキャン。** ディレクトリ自体が消えると stock Wings が返す 404 を
  障害扱いしていた。Wings が明示したディレクトリ不在は空一覧として照合する。
  サーバー不在や異常な応答は取得失敗として扱う。
- **PHP 8.5。** Datapack のワールド検出で保存前のモデル ID をキャッシュキーにすると
  非推奨通知が出た。モデル ID が未確定の場合のキーを修正した。
- **テスト環境。** 日本語のローカル Panel でも、英文を検査する PHPUnit は英語に固定した。

## 実機で通過した操作

CachyOS、PHP 8.5.14、Pelican Panel / Wings v1.0.0、SQLite、標準 Docker。
Panel は `127.0.0.1:8000`、Wings は検証用設定で `127.0.0.2:8080`。
公式 Egg から作成したサーバーは Calcite 1,536 MiB、Paper 1,536 MiB、Fabric 2,560 MiB。
Panel に登録された検証サーバーの割当合計は 5,632 MiB。PHPUnit 1,288件、PHPStan、Pint が通過した。

| 対象 | 確認した結果 |
| --- | --- |
| Fabric 1.21.1 / Modrinth | Fabric API `0.116.18+1.21.1 → 0.116.19+1.21.1` を導入・更新・削除。実ファイルを SHA-512 照合。 |
| Paper 1.21.11 / Modrinth | ViaVersion `5.13.1 → 5.13.2` を導入・更新・削除。実ファイルを SHA-512 照合。 |
| Paper 1.21.11 / Spigot | LPC の実 API 履歴 23 件を取得。3.7.2 を実配布経路から導入し、JAR の配置と削除を確認。 |
| Calcite nightly-2026-12-28 / 公式ストア | ストアの鍵と索引の署名を検証。Safe Native の Calcentials `0.1.0 → 0.5.0` と WASM の Ridgeline `0.3.1 → 0.4.0` を導入し、同じ一括更新で両方を更新して削除。 |
| Calcite / Trusted Native | Bedrock Identity `0.2.0 → 0.3.1`。Filament のバージョンダイアログで警告を表示。未確認の導入が拒否され、一括更新から除外された。明示確認付きの導入・個別更新と削除を確認。 |
| Calcite / 外部ファイル操作 | Wings のファイル操作で `outside.calcite` を追加、同名で置換、削除。キャッシュの件数は `0 → 1 → 1 → 0`、識別結果は `Ridgeline 0.3.1 → 0.4.0 → なし`。各変更で再照合が1件だけ実行され、変更がない状態では再照合が発行されなかった。 |
| Fabric / Modpack | Modrinth の [Server Optimization](https://modrinth.com/modpack/server-optimizationn) を `1.21.1-3.1 → 1.21.1-4.1`。各版でプレビュー、Pelican の完全バックアップ、キューによる適用を実行。更新後の管理対象17ファイルの SHA-256 と、旧 ModernFix JAR の削除を確認。 |

Calcite のキーワード検索とカテゴリの組み合わせ、Modrinth の Minecraft バージョンと
ローダーの組み合わせを確認した。Wings で空のプラグインフォルダーを一時退避し、
フォルダーがないときにも空一覧の指紋を取得できることを確認した。

Modpack の単独アンインストールは既存 UI にない。上の削除結果は更新差分に含まれる
旧管理ファイルの削除。Minecraft の EULA 設定はそのままで、3 種類のサーバーは Docker
コンテナで EULA チェックまで起動した。更新後の Fabric は 84 モジュールを認識した。
Calcite プラグインのランタイム内ロードとプレイヤー接続は未検証。

## GitHub の作者情報

PR の既存381コミットを Git の作者・コミッター欄と GitHub API のアカウント照合結果で
比較した。作者の割り当ては `kazaminosuke` 102件、`codex` 203件、`claude` 54件、
`dot` 2件、GitHub 上で未割り当て20件だった。

`7351f07` と `884ad68` には作者として `dot@users.noreply.github.com` が記録されており、
GitHub API は作者を `dot`（プロフィール表示名 Shuhei KONDO）、コミッターを `codex`
と返す。別アカウントへの帰属はこの2コミットで再現した。新規コミットには GitHub
アカウント ID を含む `kazaminosuke` の noreply アドレスを使用した。既存コミットの
履歴は保全した。 [7351f07](https://github.com/kazaminosuke/pelican-mod-manager/commit/7351f07)
[884ad68](https://github.com/kazaminosuke/pelican-mod-manager/commit/884ad68)

## 0.2.0-pre.4 の追加検証

同じ CachyOS のローカル Panel、Wings、Docker で、公式ストアの2件を
同じ一括更新の対象にした。

| プラグイン | 確認画面の表示と更新結果 |
| --- | --- |
| Bedrock Identity | `0.2.0 → 0.3.1`。Trusted Native がサーバープロセスの権限でコードを実行する警告を表示。 |
| Nowhere | `1.0.0 → 1.1.0`。WASM Sandboxed から Safe Native Calx への実行区分の変更を表示。 |

確認なしでキューに入れたジョブは2件ともスキップした。Filament のモーダルを開くだけ、
またはキャンセルした場合はジョブを発行しなかった。確認後は2件とも更新し、Wings 上の
バンドルを SHA-256 で照合した。更新対象のハッシュが確認後に変わった場合は PHPUnit で
スキップを確認した。ランタイム内ロードとプレイヤー接続の検証範囲は前節と同じ。

作者欄を `Dot (AI) <dot@ai.invalid>` に修正した。対応する新しいコミットは
`7351f07 → cc9e0fb`、`884ad68 → ce1d74b`。事前に Git bundle を作成し、履歴だけを
書き換えた時点で、先端のツリーと各コミットのファイル内容が一致することを確認した。
親が変わった既存署名付きコミット46件は、書き換え前の署名を元のコミットとともに
bundle に保全した。

`plugin.json` のバージョンは `0.2.0-pre.4`。同一リポジトリの開発 PR では、実際の
PR HEAD にあるプレリリース番号を自動公開する。PR から安定版を公開せず、外部 fork の
PR には公開権限を与えない。公開済みプレリリースと配布対象ファイルおよび変更履歴が
同じなら main への squash merge 時に既存 Release を再利用する。配布内容や変更履歴を
変える場合はバージョン更新が必要。プレリリースは Panel の `update.json` と GitHub の
Latest を変更しない。PR 公開とマージ後の再利用はローカルの隔離 Git/gh モックで検証し、
この環境では実際の main merge は行っていない。

## Calcite の依存関係と権限設定

ローカルの Panel v1.0.0、Wings v1.0.0、公式 Calcite Egg
（`nightly-2026-12-28`、Minecraft 26.4.1）で検証した。Calcite のメモリ割当は
1,536 MiB、全サーバーの合計は 5,632 MiB。

- Bedrock Identity 0.3.1 が入った状態で Bedrock Bridge 0.2.0 の版を選択した。
  Filament の確認画面に Bedrock Identity 0.2.0 が表示された。確定後に Wings の
  ファイルと管理メタデータへ両方の 0.2.0 が反映された。
- Bridge が必要とする Identity の削除と、条件を外れる Identity 0.3.1 への更新を
  拒否した。Bridge を削除した状態では Identity 0.3.1 に更新できた。
- Filament で Identity の要求権限と設定上の有効権限を表示した。信頼設定と
  `providers` の許可・拒否、FlightSpeed の WASM 固定の追加・解除を Wings で照合した。
- Ridgeline 0.3.1 → 0.4.0 では、同じ WASM 実行区分でも追加の `persistence` を
  確認画面に表示した。確定後に Wings のバンドルが 0.4.0 へ更新された。

EULA の承認後、Wings から Calcite を起動してロードを確認した。Identity の
`providers` を拒否した起動では、Identity が `missing_capability` で止まり、
Bridge も依存先がロードされていないため拒否された。Filament で `providers` を許可し、
[Bedrock 用の公式設定](https://calcitemc.com/plugins/bedrock)に合わせて検証サーバーに
Java 21 とローカル認証プロバイダーを設定して再起動した。

起動ログのロード順は Bedrock Identity 0.2.0（Native）、Bedrock Bridge 0.2.0（Native）、
FlightSpeed 1.0.0（WASM）、Nowhere 1.1.0（Native）、Ridgeline 0.4.0（WASM）だった。
Calcite は5件のロード成功とサーバー起動完了を記録した。Bridge は Geyser Preview
398 の取得後に `Bridge startup completed` を記録した。プレイヤー接続は未検証。
検証後はサーバーを停止し、変更前の起動コマンドと設定ファイルを復元した。
検証サーバーの EULA 承認は保持した。
