# Netarium テストスイート構成ガイド

Netarium の自動テストは、外部パッケージ（PHPUnit や Jest 等）を必要とせず、各実行基盤の標準機能（PHP 組み込みサーバー + cURL、Node.js 組み込みテストランナー `node:test`、PowerShell）で完全に自己完結して動作します。

---

## 1. 概要と実行方法

実行範囲は[開発ガイドの確認方針](../docs/development.md#確認の範囲と再実行)に従って選びます。
本書はテストの一覧と実行方法であり、全コマンドを変更のたびに実行するチェックリストではありません。
通常の機能追加・局所修正は直接関係するテストを選び、コア改修・広範な変更・リリース判定で全件回帰へ広げます。
文書のみの変更では、リンクと記述の整合を確認し、動作テストは行いません。
CI とローカルの重複を避ける判断は[役割分担](../docs/development.md#ローカルとciの役割分担)を参照してください。

### PHP API 回帰テスト
```powershell
php tests/regression_test.php
# または
powershell -ExecutionPolicy Bypass -File scripts/run-tests.ps1
```
一時的な隔離ディレクトリおよび一時 SQLite DB を自動生成し、バックエンド API（Phase 0 基準）の振る舞いを検証します。

`BackupTest::testVersionCompatibilityPolicyAndCrossVersionWebRestore` は、未変更の `v1.2.0`（スキーマ 11）が出力した Web ZIP の復元、現行版（スキーマ 29）での往復、および互換範囲外の拒否を検証します。
環境変数 `NETARIUM_BACKUP_V120_ROOT` で展開ルートを指定するか、対応する `v1.2.0` タグを取得してください。
Web 復元テストでは旧版（`v1.0.0`〜`v1.1.0`）のタグや環境変数は不要です。
未指定時はローカルのタグから `git archive` で隔離コピーを作り、タグ不足では明示的に失敗します。ネットワーク取得や現行コードの版番号偽装はテスト内で行いません。
停止型完全バックアップテスト（`full-backup.test.php`）では、既存 fixture 用の `NETARIUM_BACKUP_V100_ROOT`・`V101_ROOT`・`V103_ROOT`・`V110_ROOT` に加え、公式公開版 `v1.2.0`（スキーマ 11）資材を指定する `NETARIUM_BACKUP_V120_ROOT` を利用できます。未指定時は現行コードによるスキーマ 11 fixture として動作します。
公開 `v1.5.2` の実資材試験は、下記の [公開タグ smoke](#公開タグ実プログラムのバックアップ互換性smoke) を実行します。
Public `v1.2.0` タグは次のように取得できます。

```powershell
git fetch https://github.com/LGUG-jp/netarium.git refs/tags/v1.2.0:refs/backup-compat/public-v1.2.0
```

（取得 ref の peeled SHA は `6802576c3e54ffc82aae6f2b88a0c81ba72e120e` です）

<a id="ログインの直接fastcgi並行回帰204"></a>

### ログインの直接FastCGI並行回帰

```powershell
php tests/login-fastcgi.php --php-cgi=C:\php\php-cgi.exe
```

PATHまたは明示した`php-cgi`だけを使い、隔離DBを共有する2プロセスへFastCGI要求を送ります。DELETE／WALの両方で、残り1枠の誤値／正値・成功時解除、照合中の別接続による業務書込み、CSRF不正、予約前／照合後のDB busyと再試行、worker中断による枠保持を検証します。実`password_verify`の直前で停止し、候補やハッシュを記録せずPID・版・SAPI・照合結果だけを観測します。期限後の回復は隔離DBの期限を過去へ設定した条件です。JSONLのPASSと終了コード0が合格、失敗は終了コード1、引数不足は2です。

認証世代の競合試験では、専用の合成利用者の旧パスワード照合を待機させ、実`reset_user_password` APIでハッシュ・世代を更新し、別workerの5回の実ログイン失敗で新ロックを形成します。6回目を拒否した後に旧要求を再開し、ロック行・`last_login_at`の不変、旧要求の失敗監査、未認証状態、7回目も照合前拒否を確認します。単なる直列の旧パスワード要求はこの競合の証拠として扱いません。

このコマンドはIIS構成を変更せず、IIS受入を`NOT_RUN`と報告します。実IISの`maxInstances`・worker到達・OPcache反映・実時間300秒の待機は[開発ガイド（配備の確認）](../docs/development.md#配備スクリプトの確認)で別に判定します。通常のPHP回帰には予約・解除・期限の固定時計試験を含みますが、`php-cgi`が必要な並行回帰は別コマンドです。ポート候補を共有するため、通常のPHP回帰と同時に起動しません。


<a id="停止型完全バックアップ復元cliテスト229"></a>

### 停止型完全バックアップ/復元CLIテスト

```powershell
php tests/full-backup.test.php
```

一時的な隔離ディレクトリで完全バックアップヘルパープロセスのRPC動作を直接検証します。WALスナップショット採取、users/パスワードハッシュ・権限の復元、未参照を含む画像実体の保持、ロック競合排他、およびZIP改ざん・欠損・余分パス・zip-slip・スキーマ/アプリ不一致・破損・展開上限・カウント不一致・整合性異常時の前段拒否と本番DB不変を検証します。

現行スキーマ 29 の往復では、ラック配置・棚板・追加 IP・IP マスタと所属・Ping 到達性・変更履歴・Config 全世代と採番状態・利用者の論理削除状態に加え、階層、共通接続、旧接続の保留と未移行 VLAN、データ品質診断の設定不要を検証します。旧スキーマの元契約検証後の隔離 DB 移行、旧契約への未知データ混入拒否、移行失敗時のライブ DB 不変も対象です。
旧完全 ZIP の移行については、32,768 件のメモを含む DB を PHP メモリ上限 24 MiB で復元できること、追加列を保持比較の対象から除外すること、移行中の旧列の値・型の変更や行削除を検出し、ライブ DB を変更せず拒否することも検証します。

<a id="docker停止型完全バックアップ復元ランナーテスト259"></a>

### Docker停止型完全バックアップ/復元ランナーテスト

```powershell
php tests/docker-backup-runners.test.php
```

隔離された一時ディレクトリで、`docker-backup-runner.php` による完全バックアップZIPの作成（SQLite VACUUM INTOスナップショット＋画像コピー＋manifest.json梱包）および `docker-restore-runner.php` による事前検証（`--verify-only`）・アトミック復元（`--apply`）、既存セッションの破棄、不整合・破損ZIPに対するロールバック保護、および全損復旧（空ホストストレージへの復元）を検証します。

<a id="docker-ci-検証59299361"></a>

### Docker CI 検証

Linux コンテナ環境または CI 上で、Docker Compose による起動、ヘルスチェック（`public/healthcheck.php`）、更新・自動ロールバック CLI（`scripts/docker-update.sh`）、全損復旧（空 Volume への `docker-restore.sh`）、および公開スナップショットからの Docker ビルドを検証します。

GitHub Actions の Docker CI ワークフロー（`.github/workflows/docker-poc.yml`）は、通常の Pull Request では自動起動しません。
手動起動（`workflow_dispatch`）またはリリース公開ワークフロー（`release-publish.yml`）からの呼び出し（`workflow_call`）により、常に全手順（`full`）を一括検証します。

### JavaScript 単体・結合テスト
```powershell
# 通常は、変更した経路に関係するファイルを明示して実行
node --test tests/link-router.test.mjs

# 起動・import・イベント登録を変えた場合は起動確認も含める
node --test tests/main-init.test.mjs

# コア改修・広範な変更・リリース判定で必要な場合の全件実行
node --test tests/*.test.mjs
```
Node.js 標準の `node:test` ランナーを使用し、フロントエンドの幾何計算・データモデル・軽量 DOM 代替による UI 操作を検証します。

### PowerShell 配備モックテスト
```powershell
# 一般権限で実行可能なモックテスト（3件）
powershell -ExecutionPolicy Bypass -File tests/uninstall-iis.test.ps1
powershell -ExecutionPolicy Bypass -File tests/iis-lifecycle.test.ps1
powershell -ExecutionPolicy Bypass -File tests/update.test.ps1

# 一般権限で PWDB 辞書の fresh/update・欠損/破損拒否だけを実行（IIS/保護 ACL なし）
powershell -NoProfile -ExecutionPolicy Bypass -File tests/setup-iis.test.ps1 -PasswordBlocklistOnly

# ファイル配置・未管理資材／junctionの拒否だけを実行（PHP/IIS/保護ACLなし）
powershell -NoProfile -ExecutionPolicy Bypass -File tests/setup-iis.test.ps1 -ReleaseManifestOnly

# DPAPI実往復と非昇格時の拒否。snapshot作成成功・実ACLの項目は管理者のみ
powershell -ExecutionPolicy Bypass -File tests/snapshot-secrets.test.ps1

# 管理者権限（SeSecurityPrivilege / UAC 昇格）が必要なテスト（7件）
# ※実 Set-Acl と bootstrap 秘密の管理者専用保管、追加辞書専用 ACL を検証します
powershell -ExecutionPolicy Bypass -File tests/setup-iis.test.ps1
powershell -ExecutionPolicy Bypass -File tests/fresh-setup-order.test.ps1
powershell -ExecutionPolicy Bypass -File tests/deployment-rollback.test.ps1
powershell -ExecutionPolicy Bypass -File tests/deployment-acl.test.ps1
powershell -ExecutionPolicy Bypass -File tests/existing-setup-acl.test.ps1
powershell -ExecutionPolicy Bypass -File tests/password-blocklist-cli.test.ps1
powershell -ExecutionPolicy Bypass -File tests/full-backup.test.ps1
```

IIS モックの試験は開発端末でも実行できます。`full-backup.test.ps1` は実 CLI の管理者確認と復元 ACL 検証を含むため、共通関数の一部を除き昇格環境が必要です。`password-blocklist-cli.test.ps1` は実 IIS の専用 Application Pool・停止サイトを一時作成し、実 NTFS ACL と PHP を検証して終了時に撤去します。ACL を伴う試験には管理者権限が必要です。
---

## 2. PowerShell 配備モックテスト (`tests/*.test.ps1`)

配備スクリプトのモック試験と、実 NTFS ACL・専用 IIS 資材を使う追加辞書 CLI 試験です。実サービスへの更新・rollback の受入とは区別します。

| ファイル | 対象スクリプト | 実行権限 | 主な検証内容 |
| :--- | :--- | :---: | :--- |
| `setup-iis.test.ps1` | `scripts/setup-iis.ps1` | **管理者** (※)。`-PasswordBlocklistOnly`／`-ReleaseManifestOnly` は一般 | fresh の未作成／空 root／既存空 manifest ディレクトリへの正規配置、二重階層の防止、未管理ファイル・隠しファイル・junction の変更前拒否。PHP・INI・Site/Binding・FastCGI のモック検証、bootstrap 秘密の実発行・既存ファイル保全・非漏洩。辞書限定モードでは PWDB の fresh/update 後の全件拒否、標準本文・metadata の欠損／破損時の診断失敗、任意追加辞書の未設定許容と更新時の保持 |
| `setup-discovery.test.ps1` | `scripts/setup-iis.ps1` | 一般 | 推奨構成・既存サイトのプレビューと停止範囲、キャンセル、ロック競合、確認後の構成変化と非対応プール ID の拒否 |
| `uninstall-iis.test.ps1` | `scripts/uninstall-iis.ps1` | 一般 | サイト・プール削除、共用 FastCGI の保護、データ保持・完全削除（`-RemoveData`）のモック検証 |
| `update.test.ps1` | `scripts/update.ps1` | 一般 | 更新事前確認での WAS／W3SVC 停止検出（自動起動なし・変更前終了）、失敗時の元例外メッセージ・発生元ファイル・行番号・スクリプトスタックトレース出力と非機密露出のモック検証 |
| `deployment-context.test.ps1` | `scripts/deployment-context.ps1` | 一般 | IIS 対象の検出・選択、PHP CLI と CGI の対応、停止中・共有プール、IPv6 と全バインディングの検証 URL、明示指定の不一致 |
| `backup-discovery.test.ps1` | `scripts/backup-full.ps1`／`restore-full.ps1`／`full-backup-common.ps1` | 一般 | バックアップ・復元の対象自動解決、`-PlanOnly`、作業先の `public`／`InstallRoot` 重複拒否、PHP・IIS サービス検査、ロック後構成変化の拒否、復元 ZIP 選択と非対話 `-Archive` 必須 |
| `manage.test.ps1` | `scripts/manage.ps1` | 一般 | 5 操作の呼出し、プレビュー引数、撤去の選択、失敗・キャンセル後のメニュー復帰 |
| `fresh-setup-order.test.ps1` | `scripts/setup-iis.ps1`／`scripts/deployment-common.ps1` | **管理者** (※) | staging検査・配置・IIS構成・秘密発行・公開の順序、秘密生成前の専用ACL。未作成／空root／既存空publicのbootstrap発行後rollback、元の空public・ACL・IIS初期状態と残留物なし、旧snapshotの既存data／外部storageの保全 |
| `existing-setup-acl.test.ps1` | `scripts/setup-iis.ps1` | **管理者** (※) | 既存setupの受付停止・要求排出・Pool停止（Starting/Stopping遷移を含む）、実NTFSのACL書込み失敗／所有者不一致、失敗時停止維持・再開失敗・元の稼働状態とDB／設定本文の保持 |
| `iis-lifecycle.test.ps1` | `scripts/test-iis-lifecycle.ps1` | 一般 | 配備ライフサイクル監査ハーネスの JSON 差分比較・状態判定ロジックの検証 |
| `deployment-rollback.test.ps1` | `scripts/update.ps1`／`scripts/deployment-common.ps1` | **管理者** (※) | 更新失敗時のスナップショットからのファイル・DB 復元、旧 NCSC のみへの復元と PWDB 残置防止、同版 PWDB 資材の欠損・改変からの復元、スナップショットへの追加辞書非混入と保持。既存 Site の location が元は無し／有り／不明の場合の除去・保全 |
| `deployment-acl.test.ps1` | `scripts/deployment-common.ps1` | **管理者** (※) | プログラムの広範な書込除去・既存Read保持、DB/config/sessionの既存明示Read除去、対象Poolだけの必要権限、bootstrap管理専用ACL |
| `snapshot-secrets.test.ps1` | `scripts/deployment-common.ps1` | 一般／管理者 | 実DPAPIの空・ASCII・Unicode秘密の往復と破損拒否、非昇格時の書込前拒否。管理者ではUsers Read親下のsnapshot保護、manifest非漏洩・session除外・復号失敗時のDB不変 |
| `full-backup.test.ps1` | `scripts/full-backup-common.ps1`／`backup-full.ps1`／`restore-full.ps1` | **管理者** (※) | UNCパス・リパースポイント・SQLite sidecar・容量不足の拒否、元状態維持に加え、実 CLI による DB・画像・認証状態の復元、セッション失効、ACL、配置失敗時の切戻しを検証 |
| `password-blocklist-cli.test.ps1` | `scripts/set-password-blocklist.ps1` | **管理者** (※) | 追加パスワード辞書 CLI の登録・更新・解除（`-Disable`）、構文検証（UTF-8・改行・重複・制御文字・容量・件数の拒否）、兄弟 manifest（`password-blocklist.json`）と本文領域（`password-blocklist/`）のアトミック切替、更新失敗時の有効 manifest 保持、専用 ACL（SYSTEM/Administrators 書込、Pool 読取専用）と継承遮断の検証 |

※ 管理者と記した 7 件は実際の管理者確認や ACL 検証を含みます（`password-blocklist-cli.test.ps1` は `WebAdministration` モジュールも必要です）。bootstrap 秘密や追加辞書領域は SYSTEM/Administrators 専用 ACL や Pool 専用権限を検査するため、非昇格の環境で保護確認を省略して実行しません。ローカルで一部だけ実行した場合は、全件成功とせず未実施ケースを明記します。

`snapshot-secrets.test.ps1`は非昇格時にsnapshot作成成功・ACL／復元のケースをSKIPと明示します。これを全ケース合格と扱いません。機密領域のDACL／所有者設定はWindowsのAccessControl APIで行い、SACLを書き換えません。別主体の実読取拒否と実IISのPool資格情報復元は[開発ガイド（配備の確認）](../docs/development.md#配備スクリプトの確認)に従って隔離 IIS で確認します。
---

## 3. PHP API 回帰テスト基盤 & スイート (`tests/suites/*.php`)

`tests/TestCase.php`, `tests/TestServer.php`, `tests/TestHttpClient.php` を基盤とし、`tests/regression_test.php` から一括実行されます。

| スイート | 主な検証内容 |
| :--- | :--- |
| `AuthTest.php` | ログインセッション管理、実効storage配下のfiles保存・旧共通session拒否・保存先障害時の非フォールバック・独立worker認証維持、未認証アクセス拒否、viewer権限、CSRF保護、画像入口保護 |
| `InitialSetupTest.php` | bootstrap秘密の必須照合・再発行失効、成功消費・永久閉鎖、登録・監査失敗のrollbackと再試行、別Cookie・独立PHP workerの同時登録 |
| `PasswordHashingTest.php` | Argon2id ハッシュ生成・照合、Unicode/UTF-8 バイト境界、旧 bcrypt 明示移行、生成失敗時の安全停止 |
| `PasswordBlocklistTest.php` | PWDB 適合上位 3,000 値・ASCII 大小文字の全件拒否、全体反復・ユーザー名/製品名の拒否、結合文字・空白・部分一致の許容、PWDB 資材/metadata の欠損・破損・誤型での fail-closed。任意追加辞書の入力構文・上限、兄弟 manifest（`password-blocklist.json`）および本文の欠損・改変・不整合時の fail-closed、未設定時の正常動作、既存 hash 照合維持 |
| `AuthenticationLimitsTest.php` | ログイン失敗と照合枠予約（5枠/300秒・中断消費・成功／期限解除）、長大・不適合ユーザー名の非保存と隔離HTTP／DB容量・応答／監査の非漏えい、再認証制限、パスワードスプレー検知・監査警告 |
| `PasswordPolicyTest.php` | 初回パスワード変更強制（admin/viewer）、管理者再設定、DB スキーマ 9→10 移行、中途失敗時のロールバック |
| `LoadSaveTest.php` | 構成データ（機器・ビュー・配置・リンク）の初期ロード、保存、リビジョン不一致（409 Conflict）競合制御 |
| `ResourceSaveTest.php` | リソース単位（機器／ビュー／系統／メモ／ラック／棚板／フロア配置参照）の保存、スキーマ 11〜16 移行、面×U×横幅衝突、両側 revision による移設、全体保存時の搭載・棚板保持、バッチ rollback、隔離 PHP での Unicode 保存・ロード・ZIP 復元 |
| `BuildingHierarchyTest.php` | 建物・フロア階層と機器の設置先の保存・削除、建物ビューの設定と位置合わせの競合、旧階層の移行・Web ZIP 変換・診断 |
| `ConnectionSaveTest.php` | スキーマ 26 からの分類・経路方向、接続・ポートの原子的保存と履歴、VLAN設定コピーの競合、未移行VLANの再設定と削除、接続削除による連鎖削除と配置解除時の残存 |
| `PortVlanMigrationTest.php` | スキーマ 27 → 28 の未移行VLANの退避、ポートへの非転記、リンク・機器の削除による連鎖削除、接続とポートの版更新 |
| `BackupTest.php` | `netarium-config` 形式 1 のスキーマ 11〜29 復元判定、設定不要・ポートの VLAN設定・未移行VLAN・共通接続・経路・保留行・採番の往復と旧構成の変換、IPAM・Config・変更履歴・ラック・図面の往復、事前退避、逆方向や未知形式の拒否、画像同一性・利用者・セッションの保全 |
| `OperationGateTest.php` | バックアップ復元や更新などの高負荷・破壊的操作時の排他ロック（多重実行防止） |
| `CsvTest.php` | 機器台帳 CSV エクスポート、インポートプレビュー/コミット、引用符・改行・日本語・空欄維持、異常系 CSV 拒否 |
| `PingTest.php` | 機器 Ping 疎通確認、ループバック対象、プライベート/パブリック IP 制限、タイムアウト分類、排他ロック |
| `DataQualityTest.php` | 未配置機器、共通接続・ポートの参照不整合、旧接続の保留、重複 IP・名前、保守期限警告、ポート・保守期限の未登録、設定不要の部分適用・管理 API・スキーマ 29 の自動整合 |
| `IpManagementTest.php` | IP マスタ・所属、同一空間の新規重複拒否・異空間許容・未分類確認、CIDR 端点・ページング・競合、診断上限超過時の原子的拒否 |
| `ChangeHistoryTest.php` | 機器・ビュー主要変更の成功時記録、期間・対象・操作者検索、90 日保持、閲覧者拒否、復元・競合との整合 |
| `DeviceConfigTest.php` | 管理者限定の本文保存・世代・差分・削除、UTF-8 バイト数・保持数・全体容量、採番と競合、秘密値の他応答・ログへの非複製、Web／完全 ZIP の保存契約 |
| `FloorPlanTest.php` | フロア図面登録、A3 自動縮小変換、EXIF 回転補正、透過 PNG 保持、寸法/容量上限（30MiB/7000px）境界 |
| `DeviceImageTest.php` | 機器写真登録、長辺 2048px 保存用縮小、サムネイル生成、ガベージコレクション（GC）処理 |
| `AuthenticatedImageCacheTest.php` | 原寸・サムネイル・図面の`private, no-store`、旧URLからの版更新、条件付き要求での画像読取、未認証・ログアウト・利用者停止・idle/absolute期限切れ・初回変更制限・エラー応答 |
| `AuditTest.php` | 監査ログ出力（認証、保存、利用者管理、復元等）、容量上限（256MiB）超過時の安全ローテーション |
| `SecurityHeadersTest.php` | 応答単位nonceとHTMLの一致・応答間非再利用、拒否／302のCSP、Report-Only切替、HSTSの明示opt-in・HTTP不送信・0による解除通知 |
| `TransportSecurityTest.php` | 設定の型・範囲、TLS／信頼IP限定XFP・バックエンドTLSとの優先順位、Cookie属性と共存、双方向ID再利用拒否、旧Cookie失効、logout・idle／absolute期限 |
| `CapacityTest.php` | 画像登録の全体108ファイル／200MiB一律上限撤去（任意クォータ）、1機器最大3枚、写真10MiB・図面30MiB境界、Web ZIP独立境界 |
| `BackupAcceptanceTest.php` | 400台×3画像（1,200枚）＋10図面でのWeb ZIP境界・非破壊復元、異環境での誤関連付けゼロ・users保全、障害注入・競合制御、容量分離の統合受入 |

Web 復元の試験では、24MiB／展開後64MiB／2ファイルの境界、スキーマ・アプリ版不一致、初回digest補完、画像欠損・不一致時の参照除外とID表示、全セッション維持を確認対象とします。ここに試験成功の証拠は追記していません。実IIS／実ブラウザでの新プレビューと復元後再読み込みは未確認です。固定仕様は[運用ガイド（復元）](../docs/operations.md#復元)を参照してください。

HTTPS分岐のHTTP試験は専用prependでサーバー変数を合成します。実TLS、IIS／FastCGI、ブラウザのCookie prefix受理・CSP違反・HSTS記憶は[開発ガイド（配備の確認）](../docs/development.md#配備スクリプトの確認)で別に確認します。JavaScriptのテンプレートfixtureは実`registerStaticListeners()`を使い、inlineイベント文字列を評価しません。

### 公開タグ実プログラムのバックアップ互換性smoke

公開版 `v1.5.2`（スキーマ 23）と旧境界の `v1.2.0`（スキーマ 11）から、候補の `version.php` を変更せずに検証します。
元版の展開ルートを `NETARIUM_BACKUP_V152_ROOT`／`NETARIUM_BACKUP_V120_ROOT` に指定します。
候補リポジトリのルートから実行してください。既存の `tmp/`、配備先、本番 storage は使いません。
公開先への書込み・タグ作成・IIS 設定変更は行いません。
PowerShell 完全 CLI 試験には管理者権限が必要です。PHP の Web／完全 ZIP 試験は非昇格でも実行できます。

```powershell
$smokeRoot = Join-Path $env:TEMP ('netarium-backup-smoke-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $smokeRoot | Out-Null
try {
    foreach ($item in @(
        @{ Version = '1.2.0'; Dir = 'v120'; Sha = '6802576c3e54ffc82aae6f2b88a0c81ba72e120e' }
        @{ Version = '1.5.2'; Dir = 'v152'; Sha = 'c7638baa9abf384d628579790ffdca1c969db361' }
    )) {
        $ref = "refs/backup-compat/public-v$($item.Version)"
        git fetch --no-tags https://github.com/LGUG-jp/netarium.git "refs/tags/v$($item.Version):$ref"
        if ($LASTEXITCODE -ne 0 -or (git rev-parse "$ref^{}") -ne $item.Sha) { throw "Unexpected public tag: $ref" }
        git archive --format=zip --output="$smokeRoot/$($item.Dir).zip" $ref
        if ($LASTEXITCODE -ne 0) { throw "Cannot archive: $ref" }
        Expand-Archive -LiteralPath "$smokeRoot/$($item.Dir).zip" -DestinationPath "$smokeRoot/$($item.Dir)" -ErrorAction Stop
    }
    $env:NETARIUM_BACKUP_V120_ROOT = "$smokeRoot/v120"
    $env:NETARIUM_BACKUP_V152_ROOT = "$smokeRoot/v152"
    @'
<?php
require "tests/TestCase.php";
require "tests/TestHttpClient.php";
require "tests/TestServer.php";
require "tests/suites/BackupTest.php";
$suite = new \Netarium\Tests\Suites\BackupTest(new \Netarium\Tests\TestHttpClient("http://127.0.0.1"));
$suite->testVersionCompatibilityPolicyAndCrossVersionWebRestore();
echo "PASS actual-tag Web ZIP smoke\n";
$suite->runPublicV152DirectUpdateAndWebRestore();
echo "PASS actual-tag v1.5.2 direct update and Web ZIP smoke\n";
'@ | php
    if ($LASTEXITCODE -ne 0) { throw 'Actual-tag Web ZIP smoke failed' }
    php tests/full-backup.test.php
    if ($LASTEXITCODE -ne 0) { throw 'Actual-tag full ZIP smoke failed' }
    powershell -NoProfile -ExecutionPolicy Bypass -File tests/full-backup.test.ps1
    if ($LASTEXITCODE -ne 0) { throw 'Isolated PowerShell full CLI regression failed' }
} finally {
    Remove-Item Env:NETARIUM_BACKUP_V120_ROOT,Env:NETARIUM_BACKUP_V152_ROOT -ErrorAction SilentlyContinue
    Remove-Item -LiteralPath $smokeRoot -Recurse -Force
}
```

`v1.5.2` の実プログラムで初期化した DB と、実 HTTP 出力で生成した Web ZIP を別々の保存領域で確認します。
通常更新は中間版を導入せずスキーマ 29 に移行し、別プロセスの起動後もデータと採番を保持します。
Web 復元はプレビューと確定を通し、復元先の利用者・認証・セッション・画像実体を変更せず、一致した画像だけ参照を復元します。
構成変換では旧施設・フロア原文、共通接続・保留・未移行 VLAN、ラック・棚板・経路・画像参照、IP 管理、履歴、Config の保存範囲を確認します。
完全 ZIP は公開 `v1.5.2`／`v1.2.0` の実プログラムで生成します。候補で隔離検証・移行を行い、`v1.5.2` は Docker 復元ランナーでの配置とセッション失効まで確認します（実コンテナは起動しません）。
PowerShell の CLI 試験は、現行版での DB・画像・利用者の復元、セッション失効、配置失敗時の切戻しを確認します（IIS 操作はモック）。
各結果は分けて記録します。環境変数が未指定の合成 fixture や、候補同士の往復を公開版実資材の合格とは扱いません。
PHP の SQLite・ZIP・GD・Argon2id が必要です。実 IIS／FastCGI、実ブラウザの受入は別途行います。

### 2.0.0 候補のリリース検証

準備 PR では、公開資材の版表記とリンク、起動時の版表示、直接関連する Web／完全 ZIP 回帰、既存 CI を確認します。
最終候補の全件回帰、実資材互換性、Docker CI `full`、Private release dry-run、実環境受入は、マージ後の固定 `main` SHA に対して判定します（詳細は [変更履歴](../CHANGELOG.md) を参照してください）。
合成環境での実ブラウザ操作と実環境（IIS／Docker）の受入は、人が対象 SHA・結果・未確認範囲を記録します。
未実施項目、SKIP、旧コードを使わない合成 fixture や候補同士の往復の成功を、正式版実資材の受入成功へ読み替えません。

---

## 4. JavaScript フロントエンドテスト (`tests/*.test.mjs`)

Node.js 標準の `node:test` を使用。「純粋ロジック（`*-data`）」と「UI・ユーザー操作（`*-ui` や `*-editor`）」、「耐障害性・競合（`*-resilience` / `*-races`）」に責務分離されています。

### リンク・経路計算
- `link-router.test.mjs`: 自動配線ルーター（幾何計算、機器矩形迂回、500/501本探索上限分岐）
- `link-route-resolver.test.mjs`: トポロジ全体のリンク解決、自動経路と手動経路の統合
- `manual-link-route.test.mjs`: 手動経路データ構造（直交化、Uターン保持、端点追従の数学的計算）
- `manual-link-route-edit.test.mjs`: 手動経路の区間ドラッグ、折れ点追加・削除操作
- `link-route-editor.test.mjs`: Canvas 上での経路編集操作と保存キュー・API 連携
- `link-route-data.test.mjs`: リンクのデータモデル、ID 採番、差分抽出、保存用バリデーション
- `link-bulk-data.test.mjs`: 複数リンク一括設定のデータ整合性
- `link-systems-ui.test.mjs`: 接続系統管理モーダルの UI 操作（色変更、作成、削除禁止等）
- `link-crossings.test.mjs`: リンク交差判定、山形ブリッジ/透過ギャップ描画計算
- `link-display-settings.test.mjs`: 交差表示と接続関係強調の独立保存、復元・保存失敗時の安全な初期値、フォーム同期
- `connection-highlight.test.mjs`: 現在ビューの単一選択からの無向 1 ホップ強調、無効端点、選択・範囲選択との連動、交差表示・リンク前景の維持

### キャンバス & 描画・ビュー
- `canvas-view.test.mjs`: Canvas のパン・ズーム、倍率クランプ、中央寄せ、全体 Fit 計算
- `canvas-context-toolbar.test.mjs`: コンテキストツールバーの表示・切り替え、排他制御
- `view-combobox.test.mjs`: ビュー検索コンボボックス（検索、IME 確定、キーボード移動）
- `rack-layout.test.mjs`: ラックの U 衝突判定、前後面・全幅・左右ハーフ幅の幾何計算、稼働状況集計
- `rack-ui.test.mjs`: ラックビューの描画、前後面表示、ドラッグ（左右またぎ全幅・中央コンテキストツールバー連動）・タップ・キーボードによる範囲選択、搭載機器の垂直・左右・斜めドラッグプレビューと衝突拒否、ダブルクリックでの変更モーダル起動、コンボボックスフォーカス時の新規登録 1 回切替、搭載機器選択時の Delete キー取り外し（台帳・配置保持）、搭載・移設ダイアログ、詳細パネルの搭載位置カード開閉と 1 行表示

### モーダル & UI ナビゲーション
- `modal-stack.test.mjs`: モーダル多重起動時のスタック管理、フォーカストラップ
- `modal-close-ux.test.mjs`: Esc・×・背景クリック時の破棄確認ダイアログ制御、フォーカス復帰
- `modal-staging-close.test.mjs`: モーダル編集中に閉じる際の下書き（staging）保持・破棄境界
- `connection-mode.test.mjs`: 接続作成モード（接続元固定、連続作成、空白ドラッグによるパン、キャンセル）
- `placement-mode.test.mjs`: 機器配置モード（新規スタンプ配置、未配置キュー、ゴースト表示）
- `management-modal.test.mjs`: 管理接続先モーダル、SSH ヘルプダイアログ
- `workspace-navigation.test.mjs`: 左パレット・タブ切り替え、フォーカス移動、ラック搭載機器の重複なし一覧表示・実 ID 移動・選択機器 Ping 連携

### 機器・台帳・編集
- `device-validation.test.mjs`: 機器入力バリデーション（Unicode 文字数、IP、日付）
- `device-type-picker.test.mjs`: 機器種別ピッカー（アイコン選択、キーボード移動）
- `device-bulk-edit.test.mjs`: 機器一括編集（空欄化、共通値、確認画面）
- `device-image-captions.test.mjs`: 機器写真のキャプション編集、文字数制限
- `ledger-view-filter.test.mjs`: 機器台帳のビュー連動フィルター
- `ledger-filter-picker.test.mjs`: 台帳フィルターのドロップダウン操作
- `ledger-review-fixes.test.mjs`: 台帳の表示・横スクロール・sticky 列の回帰検証
- `location-suggestions.test.mjs`: 設置場所・フロアのサジェスト補完

### メモ（付箋）
- `canvas-note-data.test.mjs`: 付箋メモの正規化、データモデル、文字数制限
- `canvas-notes.test.mjs`: Canvas 上の付箋作成、テキスト編集、ドラッグ移動、リサイズ、色変更、ラック注釈領域での直接 textarea 編集・パレットメモ抑止・属性保持・自動採番

### フロア図面
- `floor-plan-editor.test.mjs`: Canvas 上での直接調整（回転後の四隅ハンドル、対角固定と縦横比、拡縮中の移動、キーボード微調整）
- `floor-plan-transition.test.mjs`: 図面調整モードへの移行、不透明度の直接入力とスライダー同期、0.1° 単位の回転入力と確定、Esc 復帰、自動保存・競合処理

### 保存キュー・自動保存・競合
- `auto-save.test.mjs`: 自動保存のデバウンス、確定時の即時 flush、キュー消化
- `save-queue-resilience.test.mjs`: 通信遅延・障害、409 競合時のキュー保持と再試行
- `view-save-races.test.mjs`: 保存処理中のビュー切り替え、未適用入力と確定値の分離
- `device-drafts.test.mjs`: 機器編集の下書き保持
- `ledger-drafts.test.mjs`: 台帳編集の下書き保持
- `property-drafts.test.mjs`: プロパティパネルの下書き保持

### 認証・フォーム
- `auth-forms.test.mjs`: 認証画面のクライアント側バリデーション（Unicode 境界、文字数、エラーフォーカス）
- `form-length-feedback.test.mjs`: フォーム入力の文字数カウント表示・フィードバック

### Ping・品質診断・ダッシュボード
- `ping-result-data.test.mjs`: Ping 結果の集計、CSV シリアライズ、数式エスケープ
- `ping-results-ui.test.mjs`: Ping 結果ダイアログの表示、絞り込み、CSV ダウンロード
- `help-popover.test.mjs`: Ping・SSH ヘルプの開閉、スクロール追従、親モーダルとフォーカスの整合
- `data-quality.test.mjs`: データ品質診断モーダルのイシュー表示、修正導線
- `dashboard.test.mjs`: ダッシュボード集計モデル、グラフ・リスト表示

### 印刷
- `print-model.test.mjs`: 印刷用スケール計算、用紙境界判定、スタイルスナップショット、ラック印刷時の注釈右側フロー配置・外見属性保持
- `print-ui.test.mjs`: 印刷モーダル UI、設定変更とプレビュー即時反映、印刷実行

### その他
- `api-client.test.mjs`: フロントエンド共通 API クライアント（401 認証失効検知、容量エラー 404.13/413 ハンドリング、通信エラー処理）
- `help.test.mjs`: ブラウザ内操作ガイド（目次追従、小見出し自動展開、画像拡大ダイアログ、タブ閉鎖案内）
- `hidden-terminal.test.mjs`: 任意起動の表示専用ターミナル UI（起動、入力制限、閉鎖）
- `hidden-packets.test.mjs`: 表示専用演出（光点アニメーション、Canvas 非干渉、印刷除外）
- `main-init.test.mjs`: アプリケーション起動時の初期化シーケンス
- `palette-images.test.mjs`: 機器写真拡大ダイアログ（前後ナビゲーション、表示順序、端点制御、フォーカス復帰）
- `toast.test.mjs`: 軽量トースト通知（3秒自動消去、二重表示防止）

---

## 5. テストヘルパー (`tests/helpers/`)

- `workspace-dom.mjs`: DOM 代替環境でワークスペース全体の DOM ツリーを構築するヘルパー
- `print-dom.mjs`: 印刷モーダル用の DOM ツリーを構築するヘルパー
