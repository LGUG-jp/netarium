# Netarium リリース手順

本手順書は、Netarium の公開候補の生成、検証、同期、および公開判定の運用手順を定めます。
日常の開発手順や自動テストの実行方法は [開発ガイド](development.md) を参照してください。
Windows Server や IIS 環境における実機受入手順は [配備試験ガイド](deployment-testing.md) を参照してください。

## リリース判定時の検証

日常の機能追加で全件回帰を省略していても、リリース責任者は固定した候補コミットについて、PHP・JavaScript の全件回帰、適用対象の CI、公開前検査の結果を揃えて公開可否を判定します。
実行方法と通常開発との切り分けは[開発ガイド](development.md#確認の範囲と再実行)、テストの一覧は[テストガイド](../tests/README.md)を参照してください。
同じ候補と関連条件を確認済みの CI・ローカル結果は再利用でき、両方で同じテストを実行する必要はありません。
候補を変更した場合は差分の影響する検証を再実行し、コアや影響範囲が不明な変更では関連する全件回帰へ広げます。
過去の結果を使う場合も対象コミットと変更の影響を確認し、候補の未検証部分を残したまま合格としません。

実ブラウザの受入、対応環境の配備・更新・ロールバック、バックアップ復元互換、性能測定、[変更影響セキュリティレビュー](#変更影響セキュリティレビュー方針)は、直前リリースからの変更と既存の受入条件に応じて実施します。
各機能 PR で毎回繰り返すものではありませんが、必要な受入が未実施の場合は、その範囲とリリース可否への影響を判断記録に残します。
CI 成功だけで実環境の受入やリリース承認を代替しません。
各検証結果の対象コミット・環境・実行範囲・未確認事項を記録し、従来の公開前ゲートや承認手順は維持します。

### v2.1.0 の固定候補（#510）

準備 PR のマージ後、Private `main` の候補を 40 桁 SHA で固定し、検証の対象と結果を #510 に記録します。
同じ SHA の Lightweight CI を再利用し、PHP・JavaScript の全件回帰、Docker CI `full`、Private release dry-run（`version=2.1.0`、`private_sha=<候補SHA>`）で不足する確認を補います。
Docker CI の `Record verified source` と dry-run のマニフェストで候補 SHA を照合します。

v2.0.1 からの更新と一括切戻し、両 ZIP の順方向復元と逆方向拒否を確認します。
隔離 IIS では統合メニューと個別 CLI の 5 操作、検出・明示指定・プレビュー、更新／復元失敗時の切戻し、通常／完全撤去の削除・保持範囲を確認します。
実ブラウザの確認はミニヘルプ、建物ビュー、配置、認証失効を中心に実施します。
実機結果、ランタイム実体、未実施事項を分けて記録し、正式公開はリリース責任者が判断します。

### 2.0.0 候補の検証前提（#472）

`#472` で `version.php` を `2.0.0` に更新し、旧版からの直接更新と ZIP の順方向復元を検証しました。DB スキーマは `29`、Web 構成情報 ZIP と停止型完全バックアップ ZIP はそれぞれ形式 `1` です。
代表試験では、未変更の公開 `v1.5.2`（スキーマ 23）と旧境界の公開 `v1.2.0`（スキーマ 11）の資材を使います。マニフェストの版番号だけを書き換えた ZIP の結果は、実資材の互換性の証拠にしません。
準備 PR では公開資材を確定し、直接影響する範囲を確認します。準備 PR の成功は、マージ後の固定候補の合格や正式公開を意味しません。未公開の GHCR `2.0.0` タグは取得せず、候補は `compose.yaml` でローカルビルドします。

### v2.0.0 の固定コミット検証（#474）

準備 PR のマージ後、Private `main` の候補を 40 桁の SHA で固定します。候補 SHA、実行環境、コマンドまたは CI の URL、結果、未確認範囲を `#474` に記録します。
同じ候補・同等の条件で確認済みの結果は再利用し、先行結果を使う場合は対象 SHA と差分影響を記録します。失敗・SKIP・未実施は区別し、候補を変更した場合は影響する検証を更新します。

| 対象 | 固定候補で確認すること |
|---|---|
| 版・公開資材 | `version.php`、画面の版表示、変更履歴・リリースノート、`compose.image.yaml` の固定タグが `2.0.0` で一致すること。抽出後の公開文書・画像に内部参照、秘密・実データ、公開できない第三者素材がないこと。 |
| 回帰・型チェック | `php tests/regression_test.php`、`node --test tests/*.test.mjs`、`npm run typecheck` が成功すること。同じ候補・条件の CI 結果は重複実行しない。 |
| 更新・ZIP 互換性 | [公開タグ実プログラムの検証手順](../tests/README.md#公開タグ実プログラムのバックアップ互換性smoke)に従い、公開 `v1.5.2`（スキーマ 23）の直接更新、Web／完全 ZIP の直接復元、`v2.0.0` での往復と逆方向・不正資材の拒否を確認する。スキーマ 11 の境界は公開 `v1.2.0` の代表資材で確認する。 |
| Docker CI | 固定 SHA を指す ref で Docker CI の `full` を実行し、ログの `Record verified source` を候補 SHA と照合する。起動・永続化・更新／復旧・完全バックアップ／復元・公開スナップショットからのビルドを確認する。 |
| 公開 dry-run | Private `main` から `Private release dry-run` を `version=2.0.0`、`private_sha=<固定40桁SHA>` で起動し、二重抽出・ハッシュ、PHP／PowerShell、辞書、内部参照・相対リンクの既存検査結果を確認する。 |
| ランタイム | 候補の image ID／digest、PHP CLI／Web SAPI、SQLite（PDO／SQLite3）、Apache／IIS、OS パッケージ、GD・OpenSSL・libzip の実体を採取し、下記基準と `#473` の確認結果に照合する。可変ベースタグやソース SHA の一致だけでイメージの同一性を判断しない。 |
| 実 IIS | [配備試験ガイド](deployment-testing.md)に従い、隔離 IIS の新規配備、`v1.5.2` からの更新、版表示・health・認証、完全バックアップ／復元、一括切戻しを確認する。 |
| 実ブラウザ | 管理者と閲覧者で、建物・フロア管理、位置合わせ・2 棟比較、接続・ポート／VLAN・未移行情報、ラック・棚板、操作履歴、品質診断・ダッシュボード、経路・印刷・ヘルプを確認する。保存・再読込・競合、権限制限、CSP／XSS の受入結果も記録する。 |

リリース責任者は、残るリスクと未実施範囲を含めて `#421` で GO／NO-GO を判断します。
今回は公開対象の `.github/workflows/release-finalize.yml` も更新するため、正式公開前に [workflow 更新権限の手順](#リリースの前提条件と準備作業)に従い、`RELEASE_WORKFLOW_UPDATE=true` と専用 App の権限を確認します。

### ランタイムの確認基準

- **PHP（`8.5.13` 以上を推奨・採用基準）**：PHP の [公式変更履歴](https://www.php.net/ChangeLog-8.php)では、2026-11-19 公開の `8.5.13` に `CVE-2026-115560`・`CVE-2026-126714`（セッション関連の Critical 脆弱性）を含む 17 件のセキュリティ修正が含まれます（`8.5.11`／`8.5.12` だけでは不十分）。PHP `8.5.10` を使った開発端末の成功は、候補や配備先が修正済みである証拠ではありません。対応系列の最新セキュリティ修正版を採用し、CLI（`php` / `php.exe`）と Web SAPI（Docker `mod_php`／IIS `php-cgi.exe`）の実体を別々に確認します。Docker 構成（`docker/php.ini`）では多層防御として未使用の `session.upload_progress.enabled = 0` も設定します。
  GHCR 公開時は、候補イメージとは別にビルドした push 対象のイメージ内で PHP CLI の版を検査し、`8.5.13` 未満なら push しません。この検査は候補の Web SAPI の確認を代替しません。
- **Apache httpd / OS パッケージ**：Docker ベースイメージ（`php:8.5-apache`／Debian 13 `trixie`）では、Apache `2.4.71`（Debian `DSA-6620-1`: `apache2 2.4.71-1~deb13u1`、`CVE-2026-119618` `mod_http2` Critical RCE 等）の適用状況を確認対象に含めます。Netarium コンテナは `mod_http2` を有効化していませんが、`#474` の最終候補イメージで image ID／digest、`apache2` 版、有効モジュール（`apache2ctl -M`）、OS パッケージ実体を照合します。
- **SQLite（`3.54.1`）**：Dockerfile は SQLite `3.54.1`（3.54 系最新、`CVE-2026-119371`／`CVE-2026-119375` および 32bit ヒープ脆弱性修正済み）をハッシュ照合して組み込みます。[公式修正情報](https://www.sqlite.org/releaselog/3_54_1.html)と [CVE-2026-119586 の取得元情報](https://www.vulncheck.com/advisories/sqlite-cli-through-3.54.1-command-injection-via-recover-output)を確認します。後者は悪意ある DB の CLI `.recover` 出力を `sqlite3` へ流す条件であり、PDO／`SQLite3` によるアプリの復元とは区別し、この CLI 操作を運用で行わないことも確認します。Windows／IIS 等で PHP 同梱 SQLite を使用する場合は、実配備先で `3.54.1` 以上または該当 CVE への影響・修正状況を確認します。
- **GD / OpenSSL / libzip**：Netarium は PNG／JPEG だけをデコードするため、`CVE-2026-9672` の対象となる GIF 処理を使いません。PHP 同梱 GD については、PHP `8.5.9` でこの CVE を修正済みです。
  `CVE-2026-84786` の対象となる OpenSSL の非 SMTP DANE クライアント機能は使用していません。libzip は確認した版（Debian `trixie` `1.11.3-2`／Windows `1.11.4`）に未修正の重大 CVE は確認されていません。
  これらの結果だけでランタイム全体や候補イメージの脆弱性がないとは判断せず、`#474` で最終候補の image ID／digest と各ライブラリ実体を照合し、変化がある場合は差分を確認します。

### GO／NO-GO

- **GO の条件**：固定 SHA の必要な回帰・CI・更新／復元・権限・公開安全性を確認し、未実施範囲と既知リスクをリリース責任者が明示的に判断する。Config とバックアップの機密範囲、ランタイム更新状況も含める。
- **NO-GO の条件**：重大不具合、機密情報の露出、権限逸脱、データ欠損、更新／復元不整合、必要な検証の失敗、適用可能な重大脆弱性の未解決がある。原因不明の失敗を成功や SKIP に置き換えない。
- PR の作成・マージや版番号更新を正式公開の承認としない。最終 GO と公開操作の明示承認後に限り、既存の Private Release Publish → Public PR／CI → 人手の承認・Squash Merge → Public Tag／Release → GHCR の順で進める。



## バージョニング方針

Netarium は **Semantic Versioning**（セマンティックバージョニング）を基準に、`MAJOR.MINOR.PATCH` 形式で版番号を管理します。

- MAJOR：互換性を失う変更
- MINOR：後方互換性のある機能追加
- PATCH：後方互換性のある不具合修正

開発初期は `0.y.z` を使用し、仕様や互換性の変更を変更履歴へ記録してきました。
正式公開版として `v1.0.0` はすでに公開を完了しています。
2026 年 10 月 18 日に、Private リポジトリから抽出したスナップショットを基に、Public リポジトリへ独立コミットとして反映し、タグおよび GitHub Releases を発行しました。
公開済みの版は Public の GitHub Releases で確認します。ソースの版番号を更新しても、正式公開の承認にはなりません。
以後のリリース（`v1.0.2` 以上）では、Private リポジトリで正式な GitHub Release が公開されたイベント（`release: published`）を唯一の契機として、公開ワークフローが自動起動し Public リポジトリへの配布を進めます。

## バックアップ復元の互換性方針

バックアップ ZIP（Web 構成情報 `netarium-config` 形式 1、停止型完全バックアップ `netarium-full` 形式 1）の互換性検証は、次の原則に従います。
設計の詳細は [ADR 0004](decisions/0004-backup-version-compatibility.md) を参照してください。

- **同一 MAJOR 内の順方向互換性**：PATCH および MINOR の更新では、同一 MAJOR バージョンの過去の正式版から新版への順方向／同一版（`source <= target`）の復元互換性を維持します。
- **メジャーバージョン境界と例外経路（MAJOR 1 → 2）**：異なる MAJOR バージョン間の無条件な直接復元は許可しません。ただし、既存利用者のデータを保持するため、元アプリ版が正規の安定版 SemVer `1.0.0`〜`1.5.2` かつ元 DB スキーマが厳密整数 `11`〜`23` の場合に限り、`2.x`（現行スキーマ 29）への明示的な順方向互換経路を許可します。`2.x → 1.x`、`1.5.2` を超える `1.x → 2.x`、その他の MAJOR 跨ぎは拒否します。
- **逆方向復元の拒否**：新版で取得したバックアップから旧版への逆方向復元（例：`2.0.0` から `1.5.2` への復元、または同一スキーマ内の逆方向復元）は許可せず、前段で安全に拒否（fail-closed）します。
- **出所情報と 3 段階検証**：`application_version` は出所情報と互換判定に用いるものであり、真正性の証明ではないため、版番号だけで元契約の検証を省略しません。ZIP 形式（`netarium-config`／`netarium-full`、形式バージョン `1`）、DB スキーマ版（`11`〜`29`）、テーブル構造、列型、外部キー制約、採番カウンタ、画像参照、認証状態について、元契約の厳密検証・変換または隔離 DB 移行・復元先契約の再検証の 3 段階を満たすことを要求します。
- **通常アプリ更新と切戻しの区別**：通常アプリ更新では既存の対応する旧 DB（例：`v1.5.2` のスキーマ 23）から中間版を順次導入せず、`migrateDatabase()` で最新スキーマ 29 へ直接移行します。更新前には停止型完全バックアップを取得し、失敗時や旧版切戻し時はプログラムコードだけを切り戻さず、同時点のプログラム・DB・画像・設定を一括復元します。更新完了・正常稼働確認後は速やかに新版環境の停止型完全バックアップを新規取得します。
- **代表的実 ZIP による自動回帰**：全過去版の組み合わせを毎回実機で再試験するのではなく、既存のスキーマ別テストと代表実資材（未変更の公開 `v1.5.2`＝スキーマ 23、既存公開 `v1.2.0`＝スキーマ 11）を用いた代表試験で確認します。未実施の環境依存試験や SKIP は成功扱いしません。
- **未対応契約の拒否**：未知の ZIP 形式・非整数または未対応の形式バージョン、未対応スキーマ・移行経路、不正な SemVer や保存契約は拒否します。アプリ版ごとの許可行は追加しません。

Web ZIP（構成 29 テーブル）は構成情報と照合済み画像参照だけを置換して利用者・認証・全セッション・画像実体を変更せず、Config は各機器直近 1 世代を保存します（過去の形式 1 全世代 ZIP の取込互換は維持）。
停止型完全 ZIP は SQLite DB 全体（利用者・論理削除 `users.deleted_at`・採番・全世代 Config 含む）と画像実体を同一世代として復元し、既存セッションを失効させます（環境設定・セッションファイル・監査ログ・任意追加辞書は含みません）。
Web／完全 ZIP の形式番号は `1` のままであり、版番号更新だけを理由とするスキーマ変更や形式番号変更は行いません。

## リポジトリ構成と公開基本方針

Netarium は、公開リポジトリ `LGUG-jp/netarium` を開発・配布双方の正本として単一リポジトリで運用します（v2.1.0 まで使用していた旧 Private 開発リポジトリ `LGUG-jp/netarium-dev` はアーカイブ保管としています）。

リリース公開は以下のシンプルな流れで行います。

1. `main` ブランチへリリース準備の変更（`version.php`、`CHANGELOG.md`、リリースノート、`compose.image.yaml` 等）を PR 経由でマージし、必要な自動テストおよび Docker CI（`.github/workflows/docker-poc.yml`）の合格を確認します。
2. メンテナーが `LGUG-jp/netarium` の GitHub Releases から `vMAJOR.MINOR.PATCH` 形式のタグを指定して正式リリースを公開（`release: published`）します。
3. リリース公開を契機に `.github/workflows/release-finalize.yml`（Publish release image）が自動起動し、タグと `version.php` の一致確認、Docker イメージのビルド・スモークテストを経て、固定バージョンタグ `ghcr.io/lgug-jp/netarium:<MAJOR.MINOR.PATCH>` を GHCR へ公開します。障害時の再公開は `workflow_dispatch` でタグを指定して実行できます。

> **注記**：以下の表および旧 2 リポジトリ分離運用（`netarium-dev` → `netarium` 同期）の記述は v2.1.0 までの運用履歴です。今後のリリースでは上記の単一リポジトリ手順と、下部の「変更影響セキュリティレビュー方針」を適用します。

| 役割 | リポジトリ名 | 公開範囲 | 内容 |
| --- | --- | --- | --- |
| 開発の正本 | `LGUG-jp/netarium-dev` | **Private** | 開発作業、Git 履歴、内部 Issue、内部 PR、セキュリティ監査記録、内部運用手順 |
| 配布の正本 | `LGUG-jp/netarium` | **Public** | 配布用ソースコード、公開ドキュメント、公開タグ、GitHub Releases、外部窓口 |

公開にあたっては、以下の原則を適用します。

- **Private 情報の非公開原則**：Private 側のブランチ、Git コミット履歴、内部 Issue や PR の番号、内部議論、および監査資料を Public リポジトリへ mirror または push しません。
- **イベント駆動と無条件自動反映の禁止**：Private `main` への通常 push や、単なるタグ push、定期スケジュールを契機とする Public への自動反映は行いません。
  アプリ本体の公開配布は、Private 側で正式な GitHub Release が公開（`release: published`）され、かつ `v1.0.2` 以上であることを唯一の開始条件とします。ドキュメントの先行更新には後述の Docs-only 手動 PR を例外として認めます。
  手動の `workflow_dispatch` による新規公開の開始も行いません。
- **公開前ゲートの優先**：Public 側へのブランチ作成や PR 作成もソースコードの外部公開にあたります。
  アプリ本体の正式リリースでは、Private 側での固定タグ・コミット祖先検証、資格情報を持たない環境でのスナップショット抽出と検査、ならびに別 runner での独立抽出照合が完了するまで、Public への書き込みは行いません。Docs-only は後述の限定確認を先に行います。
- **ブランチ保護と必須レビューの遵守**：Public `main` のブランチ保護（Pull Request レビュー承認 1 件以上必須、force-push 禁止、ブランチ削除禁止、`enforce_admins=true`、バイパス禁止）を維持します。
  リリース PR と Docs-only PR は、運用担当者（管理者）が差分および必要な CI 合格を確認して Approve し、Squash Merge を実施します。
- **イベント駆動による責務分離**：Private 側の公開ワークフローは Public リリース PR の作成と検証までを担当し、レビュー待ち（`review-pending`）で処理を停止します。
  同期エンジンによる承認、マージ、および CI の監視は行いません。
  Public `main` へのマージ push を契機として Public 側の確定ワークフローが起動しますが、注釈付きタグ作成、GitHub Release 発行、Latest 更新、および作業ブランチ削除は、専用リリース PR のマージだけを対象とします。Docs-only PR のマージは確定対象外です。
  定期スケジュールによる監視や永続台帳は用いず、障害復旧は Actions 画面からの再実行（または手動確定）で行います。
- **外部PRと専用リリースPRの区別**：Public リポジトリへ投稿される通常の外部 Pull Request と、GitHub App（`netarium-release-publisher-lgug[bot]`）が作成する専用リリース PR（`Release vX.Y.Z`）を厳格に区別します。外部 Pull Request は Public `main` へ直接マージしません。例外は検証済みの専用リリース PR と、後述の Docs-only 手動 PR に限り、どちらも運用担当者が手動で Approve して Squash Merge します。

### ドキュメントのみの先行公開（Docs-only 手動 PR）

正式リリースを増やさず、公開済みアプリの説明を改善するための例外です。専用 Action や自動同期は追加しません。

1. **対象を限定する**：Private `main` に反映済みで、Public 側に公開可能な `README.md`、`CONTRIBUTING.md`、利用者向け Markdown ガイド、公開用スクリーンショット画像のみ。ソースコード、実行用 HTML/PHP、配備ファイル、ワークフロー、`version.php`、`CHANGELOG.md`、リリースノートは含めません。公開済み版に未搭載の機能を紹介しません。
2. **公開前ゲート（Public への最初の書き込み前）**：Private `main` 上の対象コミットに対する Lightweight CI（Gitleaks コミット検査を含む）の合格結果を同一コミット・同一内容の条件で再利用するか、対象ファイルに対するローカル `gitleaks` 検査および `scripts/export-public-snapshot.mjs` による公開向け変換・リンク・秘密情報検査を実行し、秘密情報・内部 URL・内部 Issue/PR 番号の非混入と公開済み版との記述整合、リンク・画像の存在（新規画像は目視確認）を確認します。検査失敗・秘密情報検出・未確認がある場合は Public へのブランチ作成や push を行わず停止します。アプリ変更がない限り正式リリース用の全件回帰や Docker 検証は不要です。
3. **Public 手動 PR**：Public `main` を起点に `docs-only/...` の専用ブランチを作成し、前項で検査済みの対象ファイルのみから単一（または必要最小限の）新規独立コミットを作成して反映します（Public 側の独立した Git 履歴を維持し、Private 履歴の結合や、後続コミットで秘密情報を削除する履歴の持ち込みを行いません）。`Docs-only: ...` の PR を `main` 向けに作成し、公開後の補完検査である Public 側 Lightweight CI・ブランチ保護・人によるレビュー承認を経て Squash Merge します。外部貢献 PR の直接マージは禁止のままです。
4. **版番号と配布物は維持**：`v2.0.0` などの新しいタグ、GitHub Release、GHCR イメージは作成しません。既存の公開タグと配布物も変更しません。Public のリリース確定処理は Docs-only PR を対象外として扱います。
5. **次回リリースとの整合**：更新内容は Private `main` に残し、次回の正式公開スナップショットでも同じ内容が含まれるようにします。Public だけを正本として修正しません。

## 外部Issue・PRの受付とPrivate取り込み運用

Public リポジトリ（`LGUG-jp/netarium`）に外部から寄せられる Issue や Pull Request について、外部貢献を歓迎しつつ、開発正本を Private（`LGUG-jp/netarium-dev`）に一本化して管理するための運用手順を定めます。

### 基本原則と責務分離

1. **受付窓口と開発正本の分離**:
   - Public リポジトリはバグ報告、機能提案、外部 PR、利用者との対話の**受付窓口**です。
   - Private リポジトリは実装、保存、テスト、内部 PR、セキュリティ監査、開発履歴の**唯一の正本**です。
   - 両リポジトリの Git 履歴は独立しており、`git merge --allow-unrelated-histories` などで履歴を結合してはなりません。
2. **通常PRの直接マージ禁止**:
   - Public リポジトリに投稿された外部 PR は**直接 Public `main` へマージしません**。
   - Public `main` にマージできる Pull Request は、正式リリース公開を契機として GitHub App が作成した専用リリース PR（`Release vX.Y.Z`）と、前節の Docs-only 手動 PR のみです。
   - Public 上での通常の外部 PR のマージや、Docs-only 以外の任意ブランチの直接作成、タグや GitHub Release の直接作成は行いません。
3. **独立した同期機構の不採用**:
   - 外部 PR 対応のために独立した同期ボット、双方向同期機構、恒常的な追加監査は作成しません。既存の「Private 側での開発・検証 → 正式リリース公開による一方向スナップショット同期」のフローを唯一の同期機構とします。

### Public Issue の受付と対話・クローズルール

1. **対話と受付**:
   - Public Issue は Public 上で受付、一次返信、採否判断、進捗報告を行います。
   - すべての Public Issue を Private 側へ自動複製（同期）しません。
2. **Private 側の追跡**:
   - 提案を採用しコード変更が必要なものに限り、Private 側に小さな追跡 Issue または PR を作成します。
   - 公開側の Issue/PR 番号や URL、内容は **Private 側にのみ** 記載して構いません。
3. **Public 側での情報統制（非公開情報の秘匿）**:
   - Public 側の Issue、PR コメント、議論に、Private 側の Issue/PR 番号、内部 URL、コミット SHA、内部資料への言及を**一切記載してはなりません**。
   - Public 向けの説明では「開発元で検証し、正式リリースに含める」といった中立的な表現を用います。
4. **Issue の完了とクローズ**:
   - 採用した変更の Public Issue は、原則として**正式リリースへの反映確認後**に、反映された対象バージョン（例: `v1.3.0`）を伝えてクローズします。
   - 採用を見送る場合は、その理由を丁寧に説明した上でクローズします。
5. **セキュリティ脆弱性・秘密情報**:
   - 脆弱性や機密情報は Public Issue/PR で取り扱わず、`SECURITY.md` に記載された非公開窓口へ速やかに誘導します。

### Public PR のレビューとクローズルール

1. **差分レビューと採否**:
   - 公開 PR の差分をレビューし、採用する修正のみを切り出します。無関係なリファクタリングや追加変更が混在している場合は分離します。
   - 外部 PR の採用決定が即時リリースを意味するものではありません（次回以降のリリース計画に組み込まれます）。
2. **投稿者への返信と対話**:
   - Public 側で投稿者へ謝意を伝え、レビュー中、採否、開発元への反映予定を返信します。
3. **Public PR のクローズ**:
   - Private 側への取り込みと統合が確定した段階で、元の Public PR に対し「開発元へ取り込んだため、このPR自体はマージせずクローズする」旨を説明した上で**原則クローズ**します。
   - Private 側での実装や検証が未完了の段階で早まってクローズしてはなりません。

### 外部貢献のクレジット（謝辞）

- 採用された外部貢献を Private 側へ取り込む際は、元のライセンス条件、著作権表示、必要な NOTICE、および貢献者情報（コミット作者、`Co-authored-by` 等）を保持します。公開可能な範囲で正式リリースの `CHANGELOG.md` および GitHub Releases（リリースノート）へ謝辞・クレジットを記載します（ただし Private の内部履歴を Public へ直接同期してはなりません）。
- 取り込み時は、[CONTRIBUTING.md](../CONTRIBUTING.md#ライセンスとcontribution) に沿って提供権限・第三者素材や AI 生成コードを含む利用条件・ライセンス適合性、および機密情報・不正コードの非混入を確認します。権利帰属や提供権限に疑義がある場合は、取り込みを保留して確認します。

### ローカル取り込み標準手順

外部 PR の差分を Private 開発リポジトリへ安全に取り込む標準手順は以下のとおりです。

```text
[外部Public PR] ──(読み取りclone & git diff)──> [patchファイル]
                                                      │
                                            (git apply --check / 適用)
                                                      ▼
[Private作業ブランチ] ──(テスト・CI・PR)──> [Private main] ──(正式リリース)──> [Public main]
```

1. **Public リポジトリの読み取り clone**:
   Public リポジトリを、Private の作業ツリーとは別の独立したフォルダへ読み取り専用として clone します（作業者は Public リモートへ push しません）。
   ```bash
   git clone https://github.com/LGUG-jp/netarium.git public-netarium
   cd public-netarium
   git fetch origin pull/<PR番号>/head:pr-<PR番号>
   ```
2. **PR 差分のパッチ化**:
   ベースコミットとの差分をバイナリ対応パッチとして出力します。
   ```bash
   git diff --binary origin/main...pr-<PR番号> > /path/to/pr-<PR番号>.patch
   ```
3. **Private 側での作業ブランチ作成と適用**:
   Private リポジトリで最新 `main` から作業ブランチを作成し、パッチの適用可能性を事前検査した上で適用します。
   ```bash
   cd /path/to/netarium-dev
   git checkout main && git pull origin main
   git checkout -b feature/<issue>-import-pr-<PR番号>
   git apply --check /path/to/pr-<PR番号>.patch
   git apply /path/to/pr-<PR番号>.patch
   ```
   ※ 文脈不一致や差分衝突が発生した場合は、安易に強制適用せず、手作業で差分を移植・統合します。
   ※ 独立した Git 履歴を `git merge --allow-unrelated-histories` で結合してはなりません。
   ※ 元のライセンス条件・著作権表示・NOTICE・貢献者情報（必要に応じた `--author` や `Co-authored-by`）を保持し、権利帰属や提供権限に疑義がある場合は取り込みを保留します。
4. **検証と Private PR 作成**:
   [開発ガイド](development.md) に従って関連テストおよび既存 CI を確認し、Private PR を作成して通常どおり `main` へ統合します。
5. **正式リリースを通じた Public 反映**:
   Private `main` へマージされた変更は、次の正式リリース（`release: published`）の公開フローにより、Public リポジトリへ安全に同期・配布されます。

## 認証情報と権限設計

リポジトリ間の同期には、最小権限に絞った **GitHub App** の一時トークンを使用します。
個人用アクセストークン（PAT）には依存しません。

### GitHub App の権限と配置

Public リポジトリへの書き込みには、専用の GitHub App を利用します。
付与する権限は以下の範囲に限定します。

- `contents: write`（リリースブランチの作成、コミットの反映）
- `pull_requests: write`（Public `main` 宛ての Pull Request 作成）
- `administration: read`（ブランチ保護設定の確認）
- `workflows: write`（リポジトリ変数 `RELEASE_WORKFLOW_UPDATE` が `true` の場合のみ一時トークンへ要求）
- `metadata: read`（リポジトリ情報の取得）

以前の設計に含まれていた `checks: read` および `statuses: read` は除去しました。
同期エンジンは PR 作成後に処理を停止し、CI 監視や自動マージを行わないためです。
また、タグ作成や GitHub Release の発行は Public 側の確定ワークフローが担当するため、App トークンはこれらの書き込みを行いません。

公開対象の `.github/workflows/`（`release-finalize.yml` 等）を追加または変更する場合に限り、専用 App に `workflows: write` 権限を許可します。
リポジトリ変数 `RELEASE_WORKFLOW_UPDATE` が `true` の場合のみ、この権限を一時トークンへ要求します（単一ポリシーによるオプトイン）。
未承認または権限不足の状態で workflow を更新しようとした場合は、GitHub 側の拒否で停止し、自動で権限を広げません。

App のインストール対象は、Public リポジトリ（`LGUG-jp/netarium`）に限定します。
Private 開発リポジトリ（`LGUG-jp/netarium-dev`）には書き込み権限でインストールしません。
専用 GitHub App の設定情報として、App ID（`vars.RELEASE_APP_ID`）、宛先リポジトリの数値 ID（`vars.RELEASE_PUBLIC_REPOSITORY_ID`）、および秘密鍵（`secrets.RELEASE_APP_PRIVATE_KEY`）を Private リポジトリの GitHub Actions 設定に保持します。

初回 `v1.0.2` 配布において Public に確定ワークフロー（`.github/workflows/release-finalize.yml`）が反映されたため、workflow に変更がない配布では `RELEASE_WORKFLOW_UPDATE=false`（または未設定）へ戻して運用します。

v1.0.2 の初回イベント駆動リリースでは、Public PR #2 が通常の Merge Commit でマージされたため、Squash Merge を前提とする確定スクリプト（`release-finalize.mjs`）のツリー検証条件で停止し、Public の正式タグ・GitHub Release・Latest は未完了となりました。
続く v1.0.3 の準備を経て、Docker 正式サポートを含む v1.1.0 の本番同期および確定を完了しました。
以後のリリースでもこの確立されたイベント駆動リリース方式を維持し、準備 PR を Private `main` へマージした後の固定コミットに対してリリース検証を実施し、人間の正式公開 Go 判断を得た上で正式タグと GitHub Release を Publish して公開ワークフローを起動します。
同期エンジンは、Public 側に自身より新しい安定リリースが存在する場合、新規 PR の作成を拒否します。
また、GitHub API のレート制限を考慮し、書き込み間隔の制御（8 秒以上の間隔）と再試行上限（累積 120 秒）を維持します。

### トークンの発行契機と検証ゲート

ワークフローは三段階の検証ゲートとジョブ分離を備え、実行直後にトークンを発行しません。

1. **第 1 ゲート（事前検証と公開判断：prepare ジョブ）**：コントローラー（`scripts/release-control.mjs plan`）が Private `main` のチェックアウト上で、既定の `GITHUB_TOKEN`（`contents: read`）による GET のみを用いて Private リポジトリの API を照会します。
   - 対象リリースがドラフトやプレリリースでなく、公開済み正式リリースであること
   - バージョンが `v1.0.2` 以上であること（SemVer BigInt 比較。`v1.0.0` および `v1.0.1` の過去分は補完しません）
   - リリースタグの実体コミット（peeled tag SHA）が Private `main` の祖先に含まれること
   - 実行器が Private `main` の固定コミット SHA に一致していること
   これらに合格した場合にのみ、後続の抽出ジョブへ進みます。
2. **第 2 ゲート（資格情報を持たない抽出検査と Docker 検証：candidate ジョブおよび docker ジョブ）**：両ジョブは GitHub App 資格情報や秘密鍵を一切持たない環境で、`candidate` → `docker` の順に実行されます。`candidate` のいずれかの候補が失敗すると Docker を起動しません。正常時の所要時間は延びますが、失敗候補への Actions 利用量を削減します。
   `candidate` ジョブは固定 Private コミットから公開スナップショットを生成し、二重抽出検証、実 PHP 構文検査（PHP 8.5）、PowerShell の ASCII/BOM 検査、および辞書検証を実施します。
   また、`scripts/release-sync.mjs validateContent` により、公開候補の `version.php`、`README.md`（ソース版行）、`CHANGELOG.md`（対象版見出し）、および `compose.image.yaml`（固定タグ）の整合性を自動で軽量検証します。文章中の「開発中」「準備中」「次回予定」といった暫定表現の残存については、公開候補の差分で人間が目視確認します。
   検証済み成果物は同一実行専用のアーティファクト（`release-source-v<version>-<run_id>`）としてアップロードされます。
   `candidate` の全候補が成功した後、`docker` ジョブは固定候補コミットの SHA を再利用ワークフロー（`.github/workflows/docker-poc.yml`）に渡し、外部資格情報を持たずに全段（full）のコンテナ検証を実行します。
3. **第 3 ゲート（独立抽出照合と PR 作成：publish ジョブ）**：公開ジョブは、`candidate` および `docker` の双方が成功した後に別 runner で起動します。
   `scripts/release-control.mjs verify` で Private Release を再検証した上で、同一実行のアーティファクトを取得し、`scripts/release-sync.mjs verify-source` が信頼する固定 main 実行器で同じ Private SHA を独立に抽出し、候補の全ファイルハッシュと元コミット日時を照合します。
   この runner では候補の PHP、PowerShell、スクリプトを実行しません。
   いずれかの検証が失敗した場合は App トークンを発行する前に処理を停止します。
   双方の検証と照合に合格した後に初めて GitHub App トークンを発行し、`scripts/release-sync.mjs advance` が Public の宛先数値 ID と `main` ブランチ保護を確認した上で、PR を作成または検証し、レビュー待ち状態（`review-pending`）で停止します。

### GITHUB_TOKEN の権限分離

ワークフロー実行で使用する既定の `GITHUB_TOKEN` は、リポジトリおよびジョブごとに最小限の権限を割り当てます。

- **Private 側のワークフロー**：
  - 公開ワークフロー（`release-publish.yml`）：
    - `prepare` ジョブ：`contents: read` のみを付与し、Private のリリース・タグ情報の読取りに使用します。
    - `candidate` ジョブ：`contents: read` のみを付与し、固定ソースのチェックアウトとスナップショット抽出・検査に使用します（外部資格情報や App トークンは持ちません）。
    - `docker` ジョブ：`contents: read` のみを付与し、外部資格情報を持たずに再利用ワークフローで固定候補の全段コンテナ検証を実行します。
    - `publish` ジョブ：`contents: read` のみを付与し、同一 run アーティファクトの取得と検証に使用します（Public への書込みには承認後に発行される短命 GitHub App トークンを使用します）。
  - 検査用ワークフロー（`release-candidate.yml`）：
    - `candidate` ジョブ：`contents: read` のみを付与します。スナップショットの生成と検査を dry-run で実行し、外部への書き込みは行いません。
  - 軽量 CI ワークフロー（`php-syntax-check.yml`）：
    - `checks` ジョブ：PR および main 更新時に自動起動し、`contents: read` のみを付与します。構文検査等とともに外部資格情報を持たない状態で隔離安全性テストを実行します。
- **Public 側の確定ワークフロー（release-finalize.yml）**：
  - トップレベルの権限を空（`permissions: {}`）とし、不要な既定権限を遮断します。
  - `finalize` ジョブに対してのみ、内蔵の `GITHUB_TOKEN` に `contents: write` と `pull-requests: read` を付与します。
  - マージ済み PR の検証、注釈付きタグの作成、GitHub Release の発行、Latest の更新、および作業ブランチの削除はこのトークンで実行します。

Private 側の `GITHUB_TOKEN` を Public リポジトリへの書き込みには一切使用しません。
また、API 通信時のエラーログにトークンや秘密情報が出力されないよう、スクリプト側で送出ヘッダーおよびエラーログを保護します。

### 組織プラン制約と承認統制

LGUG-jp 組織は GitHub Free プランを利用しています。
Free プランの Private リポジトリでは、ブランチ保護 API や Rulesets API が利用できず、GitHub Actions の Environments 承認機能も未設定です。

この制約に対応するため、Private 側では正式リリース公開イベント（`release: published`、`v1.0.2` 以上）の固定タグ SHA を不変の起点とし、Private `main` の祖先関係を確認した上で決定論的に公開資材を生成します。
さらに Public 側では、ブランチ保護による「最低 1 件の必須レビュー承認」と CI の合格を必須条件とし、運用担当者（管理者）による人手の監査、承認、およびマージを経由する統制構造を維持します。
専用 App が PR を作成し、管理者が個人アカウントで承認する構成により、管理者の承認が必須レビューとして正しく計上されます。

Private 側の `release: published` ワークフローは、Release タグが指すコミットの定義で実行されます。
この構成では、Private リポジトリの書込み権限を持つ担当者が Repository Secrets を扱える範囲を、GitHub App 鍵の信頼境界として扱います。Free プランでは Environments による保護を使えないため、本変更はこの境界を新たに強制しません。
運用では、Private の書込み権限を最小人数に限り、正式 Release を公開する担当者を限定します。App が作る PR は Public 側の必須レビュー 1 件、管理者を含む保護、CI を通らなければ `main` に入りません。
Public 側の確定ワークフローは `GITHUB_TOKEN` だけを使い、`main` 上で実行された定義に限って動作します。マージコミットごとに別の実行グループを使うため、後続の push が待機中の確定処理を置き換えません。
### 宛先安全機構

誤ったリポジトリへの書き込みや、リポジトリ改名に伴う取り違えを防止するため、ワークフローは宛先の検証機構を備えます。

- 宛先環境は本番 Public 配布正本（`LGUG-jp/netarium`）に固定します（`production`）。
- リポジトリ名に加えて、固有の数値 ID（`vars.RELEASE_PUBLIC_REPOSITORY_ID`）を GitHub API で照合し、期待するリポジトリと一致することを確認します。
- 検査用の `release-candidate.yml` は書き込みを行わない dry-run 実行専用であり、新規の検証用 sandbox リポジトリは使用しません。
## 公開候補の生成と非公開検証

公開資材の選定および検査は、`scripts/export-public-snapshot.mjs` を正本として実行します。

Private からの抽出では、入力コミットの全祖先を照合し、公開資材に残った Private コミットの SHA を拒否します。
正式リリースの公開前ゲートでは、Public への最初の書き込み（リリースブランチ・PR 作成）前に、Private `main` 上で Lightweight CI（Gitleaks コミット検査を含む）に合格した固定候補コミット（必要に応じてリリース前 `gitleaks dir --redact=100 .` の結果を併用・再利用）から、`candidate` ジョブの `scripts/export-public-snapshot.mjs` による全配布対象の秘密情報・Private 参照・禁止ファイル検査と二重抽出一致、および `publish` ジョブの独立抽出照合を通過した成果物のみを用いて、Public `main` を親とする単一の独立コミットを生成します。いずれかの検査・照合が失敗した場合や秘密情報が検出された場合は App トークン発行前に停止し、Public へ書き込みません。
Public 側の Lightweight CI（Gitleaks コミット検査および `--public-validation`）は、PR 作成・push 後に実行される公開後の補完検査です。`--public-validation` は公開済みの祖先を Private 履歴とみなさず、それ以外の内部参照・秘密情報・リンク検査を維持します（Private 側の抽出や独立照合には使用しません）。

### 公開対象と除外対象の管理

スクリプトは、許可リスト（allowlist）と除外リスト（denylist）に基づいてファイルを抽出します。
以下の資材は公開対象から除外します。

- Git 内部履歴（`.git` ディレクトリ配下の全データ）
- 実行時固有ファイル（`config/app.php`、`data/`、ログファイル、一時ファイル）
- 内部運用ドキュメント（`AGENTS.md`、`docs/repository-rules.md`、`docs/release.md`、`docs/deployment-testing.md`、`docs/password-blocklist-research.md`、ADR 一覧）
- 設計画像および内部受入記録（`docs/design/` 配下の PNG ファイル等）
- NCSC パスワード辞書実データおよび専用メタデータ（Issue #254 により除外確定）
- Private リリース自動化スクリプトおよびテスト（`scripts/release-control.mjs`、`scripts/release-sync.mjs`、`tests/release-control.test.mjs`、`tests/release-sync.test.mjs`）
- Private リリースワークフロー定義（`.github/workflows/release-candidate.yml`、`.github/workflows/release-publish.yml`）

一方で、Public 側の確定ワークフロー（`.github/workflows/release-finalize.yml`）、確定スクリプト（`scripts/release-finalize.mjs`）、および確定テスト（`tests/release-finalize.test.mjs`）は、公開スナップショットの選定対象（allowlist）に含めて同期します。
エクスポート処理は明示された除外対象のみを取り除くため、これらのファイルは公開スナップショットへ正しく配置されます。
また、同期エンジンは基底ツリー（`base_tree`）を指定せず完全スナップショットから新規 Git tree を構築するため、以後のリリース同期によって確定機構が削除されることはありません。
これらのファイル内には Private リポジトリ名を含めず、Public リポジトリ単体で完結して動作します。
公開文書（`README.md`、`CONTRIBUTING.md`、`SECURITY.md`、`LICENSE`、`THIRD_PARTY_NOTICES.md`、`CHANGELOG.md`、公開向け `docs/`）も同様に公開スナップショットの選定対象（allowlist）に含め、正式リリース時の単一スナップショット PR によって Public `LGUG-jp/netarium` へ同期します（Public 側の Git 履歴は独立のまま維持）。正式リリースを待たずに公開 `README.md` や `CONTRIBUTING.md` の更新を先行反映する場合は、「[ドキュメントのみの先行公開（Docs-only 手動 PR）](#ドキュメントのみの先行公開docs-only-手動-pr)」の手順を用います。

スクリプトには `--manifest-dir` オプションを指定し、マニフェスト出力先を公開資材ディレクトリ外の一時領域へ隔離します。
公開ディレクトリ内にマニフェストが混入した場合はエラーとして停止します。
### 不変マニフェストの仕様

公開候補の全ファイルおよび検証結果は、正規化された **不変マニフェスト**（`manifest.json`）として記録します。
マニフェストはキーをアルファベット順に整列した JSON 形式（末尾改行 LF）で出力し、以下のフィールドを保持します。

- `schema_version`：マニフェストのスキーマ版（`1`）
- `version`：対象バージョン（例：`1.0.2`）
- `source_private_sha`：抽出元の固定 40 桁 Private コミット SHA
- `candidate_run_id`：候補生成を実行した GitHub Actions の Run ID
- `mode`：実行モード（`dry-run`。自動配布用の抽出も、書込みのない候補生成として同じ値を使用）
- `target`：宛先環境（`production`）
- `repository`：宛先リポジトリ名
- `repository_id`：宛先リポジトリの数値 ID
- `public_base_sha`：同期先 Public リポジトリの最新 `main` コミット SHA
- `total_files`：公開ファイル総数
- `files`：公開全ファイルの相対パスと SHA-256 ハッシュ値のマップ
- `verification`：事前検証結果（2 回抽出一致、PHP 構文検査、PowerShell 構文検査、辞書検証）
- `commit_date`：抽出元コミットの日時

公開ワークフローの各実行時、`candidate` ジョブが固定 Private SHA から二重抽出検証を行い、マニフェストを確定します。
`publish` ジョブは同一 run の成果物を取得し、候補コードを実行しない独立抽出と照合します。手動で転記したハッシュ値や過去 run の候補には依存しません。

### 事前検証項目

候補生成ワークフローは、公開スナップショットに対して以下の検証を自動実行します。

1. **2 回独立抽出の再現性照合**：同一のコミット SHA からスナップショットを 2 回抽出し、全ファイルパスおよび SHA-256 ハッシュ値が完全に一致することを確認します。
2. **全 PHP 構文検査**：公開対象の全 PHP ファイル（150 件以上）に対して `php -l` を実行し、構文エラーがないことを確認します。
3. **PowerShell スクリプトの ASCII 厳格検査**：配備および運用スクリプト（`scripts/*.ps1`）に非 ASCII 文字や UTF-8 BOM が含まれていないことを検査します（Issue #263 の文字コード誤認防止）。
4. **パスワード辞書の整合性検査**：同梱する PWDB 3,000 件辞書（`resources/password-blocklist/`）の本文ハッシュおよび MIT ライセンス本文ハッシュを検証します。
5. **相対リンクおよびアンカー検査**：公開ドキュメント内のローカル相対リンクおよび見出しアンカーを走査し、リンク切れが 0 件であることを確認します。
6. **機密情報走査**：秘密鍵、API トークン、実接続文字列、Private コミット SHA、および Private Issue や PR の URL が公開ファイル内に混入していないことを正規表現パターンで検査します。

検出規則だけで、個人情報、未知の秘密、画像の意味内容、または再配布権限の問題がないことを証明するものではありません。
リリース責任者は公開候補の差分とライセンス・権利表示（`README.md`、`CONTRIBUTING.md`、`LICENSE`、`THIRD_PARTY_NOTICES.md` を含む）を確認し、機械検査で扱えない内容を最終 Go/No-Go 判定へ含めます。

## 台帳管理と状態復元の設計

過去の `v1.0.1` リリース時に作成された耐久台帳ブランチ（`refs/heads/release-ledger/...`）は削除せず、そのまま保持します。
`v1.0.2` 以降のリリースでは、新たな耐久台帳ブランチや台帳コミットは作成しません。

定期スケジュールによる監視や状態同期は行わず、各実行では新たに生成した候補と以下の実状態から検証および処理を進めます。

- **不変の固定タグ**：Private 側で公開された正式リリースのタグ実体（peeled tag SHA）を抽出し、Private `main` の祖先関係を確認して固定ソースとします。
- **Public リリースブランチと PR**：Public 側の `release/vX.Y.Z` ブランチおよび Pull Request のコミットツリーを照合し、PR の親コミットから同期開始時の Public base SHA を復元します。
- **GitHub API による実状態**：Public 側の PR レビュー承認状態、マージ状態、およびコミットツリーを API で直接照合します。

同一 run 内のアーティファクトは 90 日保持します。
障害時の回復手順は以下のとおりです。

- **Private 公開ワークフローの失敗**：Actions 画面の「Re-run failed jobs」を実行します。
  `candidate` ジョブを再実行した場合は同一の固定ソースから再生成して同一アーティファクト（`release-source-v<version>-<run_id>`）を更新します。
  `docker` ジョブを再実行した場合は同一の固定ソースに対してコンテナ全段検証を再実行します。
  `publish` ジョブのみを再実行した場合は同一実行の既存アーティファクトを再利用して検証と PR 作成を進めます。
- **Public 確定ワークフローの失敗**：Actions 画面からワークフローの再実行を行うか、手動の `workflow_dispatch` で対象バージョン（例：`1.0.3`）を指定して実行します。
  確定スクリプトは冪等に動作し、タグや Release がすでに存在する場合は内容を検証し、二重書き込みを行わずに完了します。

過去の未同期版（`v1.0.0` および `v1.0.1`）の自動補完は行いません。
## リリース運用手順

リリース作業は、Private 側での正式リリース公開を起点とし、以下の流れで進行します。

```mermaid
flowchart TD
    A["Private Release Publish<br/>（release: published）"] --> B["Prepare: 公開判断・固定タグ祖先検証"]
    B --> C["Candidate: 外部資格情報なしで抽出・実行検査"]
    C --> D["Docker: 外部資格情報なしで固定SHA full検証"]
    C --> E["同一 run artifact を別 runner へ転送"]
    D --> F["Publish: 独立抽出照合 → App トークン発行 → PR 作成・待機"]
    E --> F
    F --> G["運用担当者によるレビュー承認（Approve） ＋ CI 確認"]
    G --> H["運用担当者による Squash Merge"]
    H --> I["Public Finalize: PR 検証 → 注釈付きタグ・Release 発行 → 作業ブランチ削除"]
```

### Step 1：Private 側での正式リリース公開（Release Publish）

リリース責任者は、Private リポジトリ（`LGUG-jp/netarium-dev`）の Releases 画面から、`vX.Y.Z` 形式のタグ（`v1.0.2` 以上）を指定して GitHub Release を公開（Publish）します。

- ドラフト（Draft）やプレリリース（Prerelease）は対象外です。
- 通常の commit push や単なる tag push では公開処理は起動しません。
- 手動の `workflow_dispatch` による公開処理も行いません。
- Private Release の Publish には画面操作、または GitHub App を使用します。
  Actions の `GITHUB_TOKEN` で作成した Release は後続の `release` イベントを起動しません。

### Step 2：自動検知と事前検証（Prepare）

Private Release の公開イベント（`release: published`）により、公開ワークフロー（`.github/workflows/release-publish.yml`）が自動起動します。
定期スケジュールによるポーリング実行は行いません。

ワークフローの `prepare` ジョブは、Private `main` をチェックアウトし、既定の `GITHUB_TOKEN`（`contents: read`）のみを用いてコントローラー（`scripts/release-control.mjs plan`）を実行します。

- コントローラーは Private リポジトリの API を照会し、対象リリースが `v1.0.2` 以上であること、およびタグの実体コミット（peeled tag SHA）が Private `main` の祖先に含まれることを検証します。
- 実行器が Private `main` の固定コミット SHA に一致していることを検証します。
- 検証に合格したリリース情報（ID、バージョン、ソース SHA）と、固定された実行器 SHA を後続ジョブの matrix 出力として渡します。

### Step 3：資格情報なしでの抽出検査と Docker 検証（Candidate / Docker）

`prepare` ジョブの完了後、ワークフローは GitHub App 資格情報や外部秘密を持たない隔離環境で `candidate` ジョブを起動します。全候補の検査が成功した場合だけ、同様に資格情報を持たない別 runner で `docker` ジョブを起動します。

- **スナップショット抽出と検査（candidate）**：固定された実行器 SHA および Private コミット SHA から公開スナップショットを抽出し、2 回独立抽出一致、実 PHP 構文検査（PHP 8.5）、PowerShell 構文検査（ASCII 厳格検査）、および辞書検証を実施します。検証済みスナップショットとマニフェストを同一実行専用のアーティファクト（`release-source-v<version>-<run_id>`）としてアップロードします。
- **固定 SHA での Docker 全段検証（docker）**：固定された Private コミット SHA を再利用ワークフロー（`.github/workflows/docker-poc.yml`）に渡し、永続化、完全バックアップ・復元、更新・復旧、公開スナップショットからのビルドを含む `full` モードの全検証を実行します。

### Step 4：公開 PR の作成と待機（Publish / Advance）

`publish` ジョブは `candidate` および `docker` の双方が成功した後に別 runner で起動します。
Private Release を再検証し、同一実行の成果物を取得します。
`scripts/release-sync.mjs verify-source` が候補コードを実行せず、固定 Private SHA の独立抽出と全ファイルハッシュ・コミット日時を照合します。
いずれかの検証が失敗した場合は App トークンを発行する前に処理を停止します。
照合に合格した後に GitHub App の短命トークンを発行し、`scripts/release-sync.mjs advance` を実行します。

- エンジンは Public リポジトリの宛先数値 ID および `main` ブランチ保護（レビュー承認 1 件以上必須、force-push 禁止、削除禁止、`enforce_admins=true`、バイパス禁止）を確認します。
- Public 側の正式 Release を版番号で比較し、対象より新しい安定版が公開済みであれば新規 PR の作成を拒否して停止します。
- API 書込みレート制限（8 秒以上の書き込み間隔、最大 120 秒待機）を遵守します。
- Public リポジトリに既存のリリースブランチ（`release/vX.Y.Z`）や PR が存在しない場合、Public `main` からブランチを作成し、スナップショットを単一コミット（署名者「netarium-release-publisher-lgug[bot]」）として反映して Pull Request（タイトル `Release vX.Y.Z`）を作成します。
- PR 作成後は処理状態 `review-pending` で停止します。
- 運用担当者によってすでに PR がマージ済みであった場合は、書き込みを行わずに状態 `merged` を返して終了します。
- 同期エンジンは Pull Request の承認やマージを行わず、CI のポーリングも行いません。

### Step 5：Public 側での人手レビュー承認と Squash Merge

運用担当者は、Public リポジトリ側で GitHub App が作成した専用のリリース Pull Request（`Release vX.Y.Z`）を確認します（外部コントリビューターによる通常の Pull Request はマージしません）。

1. ファイル差分を確認し、公開除外ファイルや機密情報が混入していないことを目視確認します。
2. Public 側の GitHub Actions（構文検査等）が成功していることを確認します。
3. リポジトリのブランチ保護規則に従い、運用担当者（管理者）が PR に対する Approve（承認レビュー）を行います。
4. 運用担当者が GitHub 画面から「Squash and merge」を実行します。

#### App 作成 PR を管理者が承認する構成

GitHub App の installation token による API 操作は App に帰属するため、PR 作成者は App であり、ワークフローを起動した管理者とは別の主体です。
GitHub の必須レビューは write または admin 権限を持つ担当者の承認を数え、PR 作成者自身の承認は認めません。
このため、専用 App が PR を作成し、管理者が個人アカウントで承認する構成は、仕様上、承認 1 件の要件を満たせます。
App の user access token や管理者の PAT で PR を作成する構成には置き換えません。

現行 Public 設定は承認 1 件、CODEOWNERS 必須なし、最終 push を別の人が承認する追加要件なしで、この構成と整合します。
`enforce_admins=true` にしても管理者の承認資格は失われず、管理者によるレビュー要件の迂回を禁止します。
実動作は初回 Public PR で、作成者が専用 App の bot であること、管理者の Approve が必須レビューに数えられること、保護条件と CI が合格することを確認します。
満たさなければマージせずに停止し、レビュー件数や保護条件を緩和しません。
追加の CODEOWNERS、最終 push 承認、Ruleset を導入した場合は、その条件も満たす必要があります。

根拠は GitHub 公式の [installation token の帰属](https://docs.github.com/en/apps/creating-github-apps/authenticating-with-a-github-app/authenticating-as-a-github-app-installation)、[必須レビュー](https://docs.github.com/en/pull-requests/how-tos/review-pull-requests/approving-a-pull-request-with-required-reviews)、[ブランチ保護](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-protected-branches/about-protected-branches)を参照してください。

### Step 6：公開確定と Release 発行（Public Finalize）

運用担当者が Public 側で PR を Squash Merge すると、Public `main` への push を契機として Public 側の確定ワークフロー（`.github/workflows/release-finalize.yml`、ワークフロー名「Finalize release」）が自動起動します。

このワークフローは、Public リポジトリ内蔵の `GITHUB_TOKEN`（`contents: write`、`pull-requests: read`、トップレベル権限 `{}`）を用いて `scripts/release-finalize.mjs` を実行します。

1. **マージ済み PR の厳格な検証**：
   - 対象 PR のタイトルが `Release vX.Y.Z`、本文が `Release vX.Y.Z.` であること
   - head commit の author および committer が Netarium 専用 Bot（`netarium-release-publisher-lgug[bot]`、過去版の読み取り互換を含む）であり、署名日時が一致すること
   - head commit およびマージコミットがそれぞれ単一の親コミットを持つこと
   - Squash Merge コミットの Git tree SHA が PR head commit の tree SHA と一致すること
   - コミット内の `version.php` 定数宣言が対象バージョンと一致すること
   - コミット内の `CHANGELOG.md` に対象バージョンの見出しが存在すること
   - バージョンが `1.0.2` 以上であること
2. **順序保護と既存タグ検証**：
   - Public 側に自身より新しい安定リリースが存在する場合は処理を停止します。
   - 既存のタグを付け替える（移動する）ことは決して行いません。
     同名タグが既に存在する場合は注釈付きタグであることを確認し、内容が一致しない場合は停止します。
3. **公開資材の確定**：
   - 注釈付きタグ `vX.Y.Z` を作成します（署名者は PR head と一致）。
   - GitHub Release（`Netarium vX.Y.Z`）を作成し、変更履歴およびセキュリティ方針へのリンクを設定します。
   - Release の Latest 指定を更新します（過去バージョンへの逆行を防止）。
   - 作業ブランチ（`release/vX.Y.Z`）の SHA が PR head SHA と一致することを確認した上で、ブランチを削除します。

本ワークフローは冪等に設計されており、同一コミットに対する 2 回目の実行では書き込みを一切行わずに成功終了します。
また、通常コミットなどの非リリース push では処理を行わず静かに終了します（`state: 'ignored'`）。
マージ push 後のワークフロー実行で異常が発生した場合は、Actions 画面からの再実行、または手動の `workflow_dispatch`（入力 `version`）により回復できます。
### 検査用ワークフロー（release-candidate.yml）の運用

リリース責任者は、公開前の資材確認や dry-run 検査を行う場合、`Private release dry-run` ワークフローを手動起動できます。

- ワークフローファイル：`.github/workflows/release-candidate.yml`
- 入力パラメータ：
  - `version`：検査対象バージョン（例：`1.0.3`、先頭の `v` は含めない）
  - `private_sha`：抽出元とする Private `main` の固定 40 桁コミット SHA（小文字 HEX）

本ワークフローは本番宛先（`production`）に対するスナップショット抽出、二重生成照合、および構文検査を行い、結果をアーティファクトとして出力します。
外部への書き込み、台帳コミットの作成、予約処理、および App 認証情報の取得は一切行いません。

### リリース候補での Docker CI 手動実行

開発中の Docker・配備・復元関連の変更やリリース候補の事前確認では、必要に応じて Docker CI ワークフロー（`.github/workflows/docker-poc.yml`）を手動起動（`workflow_dispatch`）できます。
実行の対象 SHA が候補コミットと一致し、全段の検証が成功したことを確認します。

- ワークフローファイル：`.github/workflows/docker-poc.yml`（ワークフロー名「Docker CI」）
- 入力パラメータ：なし（`workflow_dispatch` による手動実行時は、常に全段を検証する `full` モードとして動作する）
- 実行対象（ref）：検証対象とするリリース候補コミットを指すブランチまたはタグ（実行後に対象 SHA を照合）

手動実行では、永続化、完全バックアップ・復元、更新・復旧、および公開スナップショットからのビルドを含む全段を確認します。
公開ワークフロー（`release-publish.yml`）は、手動実行の有無にかかわらず、固定候補 SHA に対して同一の `full` 検証を必須実行します。
正式リリースの発行契機（Private リポジトリでの `release: published` による自動同期起動）は変更しません。
## 変更影響セキュリティレビュー方針

パッチリリース（`v1.0.1` 等）のたびに、初期開発時（Issue #132）や全体レビュー（Issue #481）のような全ファイルの包括的セキュリティ監査を一律に再実施する運用とはしません。
効率的かつ安全な運用の維持を目的として、確認済み基準点からの差分と影響範囲に応じた **変更影響レビュー**（Change-Impact Security Review）を実施します。

- **変更経路の重点審査**：確認済み基準点からの Git 差分に基づき、変更があったコンポーネントおよびその呼出元・呼出先・信頼境界（認証、セッション管理、認可・CSRF、入力・容量・排他制御、バックアップ・復元、配備・ACL・CI・公開境界等）に焦点を絞ってセキュリティ影響を評価します。
- **セキュリティ要件の照合**：変更箇所が適用基準（OWASP ASVS 5.0.0 Level 2 等）および既存の安全契約（[品質不変条件チェックリスト](quality-invariants.md)、[セキュリティポリシー](../SECURITY.md)、[ADR](decisions/README.md) に記された Argon2id、CSP、HSTS、安全採番、fail-closed 原則等）を維持しているかを確認します。
- **コード外の独立確認と Go/No-Go 判定**：コード変更の有無とは独立して依存関係・ランタイム実体・公開境界・実環境確認を扱い、変更影響レビュー結果、回帰テスト結果、および公開前スキャン結果を総合してリリース責任者が公開の可否（Go / No-Go）を最終判定します。重大な懸念が残る場合は公開を停止します。

### レビュー区分と発動条件

| 区分 | 対象範囲・契機 | 確認内容と省略可否 |
|---|---|---|
| **通常 PR（差分レビュー）** | 日常の機能追加・局所修正 PR | セキュリティ変更影響レビューは行わず、変更パスに対応する `docs/quality-invariants.md` の該当節と直接影響する経路だけを確認。省略条件は同文書に従い、既存 CI は変更しない。 |
| **高リスク変更（重点レビュー）** | 認証・認可、API 入口、排他・監査、入力・容量、DB 移行、外部コマンド、ファイル・復元、配備・CI・公開同期などの信頼境界や共有契約を変える PR | PR ベースとの共通祖先から PR 先端までを対象に、該当領域と影響が届く経路だけを確認。依存・ランタイム・配布物の証跡は、変更がそこに影響する場合に限って確認。PR 上に根拠と未確認事項を短く残し、新たな必須ゲートは設けない。 |
| **リリース前（累積差分レビュー）** | 前回の確認済み基準点 SHA からリリース候補 SHA までの累積差分 | 差分が触れた領域と横断影響を確認。依存関係、ランタイム実体、公開スナップショット、必要な実環境受入は、コード差分の有無とは別に要否を判断。有効な既存 CI・検証結果を再利用し、不足分だけを確認。実施範囲は直前リリースからの変更と既存受入条件に従う。 |
| **包括レビュー（発動条件）** | (1) 認証・認可・セッション、DB/バックアップ形式、配備・公開同期の抜本刷新、(2) 大規模変更等で基準点からの影響範囲が特定不能、(3) 新たな攻撃手法・重大 CVE・インシデントにより既存前提が崩れた場合、(4) MAJOR 刷新等でリリース責任者が必要と判断した場合 | 全対象を分類（A: 実行コード / B: 設定・運用・CI・公開境界 / C: テスト・文書・CSS 境界 / D: アセット・依存）し、`S01`〜`S08` の領域別確認を行う。全入口の横断照合（`X01`）と独立再検証（`X02`）はこの区分に限る。 |

### 適用基準と領域分類（S01〜S08）

- **主基準**: OWASP ASVS 5.0.0 Level 2（必要に応じ Level 3 を参照。正式認証の取得は目的外）
- **補完基準**: OWASP Top 10:2025、OWASP API Security Top 10:2023、CWE Top 25:2025
- **固有契約**: `docs/quality-invariants.md`、`SECURITY.md`、`docs/decisions/`（ADR `0001`〜`0010`）

| 領域 | 主な対象範囲 | 主な確認観点 |
|---|---|---|
| **S01** | 認証・セッション・認可・CSRF・利用者管理・初期設定・復旧 CLI | 権限境界・パスワード方針・ログイン試行制限・監査分離・認証失効・セッション固定/寿命 |
| **S02** | API 基盤・入力検証・SQL・DB 移行・楽観ロック・容量制御 | HTTP メソッド/型境界・`OperationGate`・`BEGIN IMMEDIATE`・総数純増上限・409 契約 |
| **S03** | フロントエンド・テンプレート・DOM/SVG XSS・CSP・CSV | DOM API 化・管理 URL 検証・nonce CSP・CSV 数式対策・401/`login_required`/409 処理 |
| **S04** | 画像/図面アップロード・配信・変換・Ping/SSRF・制限 | GD メモリ見積・一時ファイル原子置換・`realpath`/`is_link`・IPv4 限定・コマンド境界 |
| **S05** | Web/完全 ZIP・互換移行・復元・不正資材・障害時保全 | ZipSlip/ZipBomb・3 段階検証・メモリ境界・ロールバック境界とポストコミット清掃分離 |
| **S06** | 機器 Config・監査ログ・変更履歴・例外・キャッシュ・隠し機能 | JSONL 容量保護枠・`.security-window` 互換・パス露出防止・`Cache-Control`・診断ルート |
| **S07** | IIS/Docker・HTTPS/プロキシ・配備/更新・公開境界・CI/CD | PHP/SQLite/Apache 最小版と硬化設定・`ReparsePoint`/ACL 事前検査・Pure ASCII・公開境界 |
| **S08** | IP 管理詳細・ヘルプ/共有・Autoloader・分類漏れ・C/D 境界 | 64-bit 整数前提・制御文字検証・静的 HTML/SVG 安全要素・秘密混入・非分類ファイル確認 |
| **X01 / X02** | 横断照合・独立再検証 | 全入口/API マトリクス・データフロー・ASVS 照合（`X01`）、根拠・到達性・既存仕様除外のゼロベース再確認（`X02`） |

### 確認済み基準点と追跡先・残余リスク

- **確認済み基準点（最新）**:
  - **再検証済み基準点 SHA**: `e14ba81f4df8e6fdf17be6f85da614491d7c232f`（`version.php`: `2.0.1`）
    - **基点包括レビュー**: `368726a96a2d5225da72762e34ac7f6d99afd539`（Issue #481。全 623 ファイルを分類 A/B/C/D へ漏れなく割当、Critical/High 0 件、確定指摘 `F-01`〜`F-42` 計 42 件）。
    - **反映済み後続修正**: PR #490（#487）、#491（#488）、#492（#489）、#494（#493）、#496（#495）。全 42 件のうち 37 件を実装・検証し、5 件を設計判断により見送り・根拠文書化。管理者 PowerShell で `tests/full-backup.test.ps1`（18/18）および `tests/deployment-rollback.test.ps1` の完走を確認済み（IIS 操作はテスト内モック）。
  - **先行参考**: #473（`8b5d454f` における v2.0.0 変更影響＋ランタイム CVE 確認、PR #476）、#461・#469（全製品コード品質レビュー・層別品質不変条件チェックリスト整備）。
- **設計判断による見送り（根拠文書化済み 5 件）**:
  - `F-27`（`viewer`→`admin` 昇格時セッション ID 非再生成）→ [ADR 0002](decisions/0002-user-management-and-auth-revocation.md)
  - `F-32`（プレビュートークン追加サーバー秘密鍵見送り）、`F-33`（`PingService` の `exec()` 維持）、`F-35`（`enable_diagnostics=false` 固定診断ルート維持）、`F-40`（`Autoloader::loadClass()` 固定名前空間専用）→ [アーキテクチャ](architecture.md)
  - 指摘 ID は [Issue #481 の確定指摘一覧](https://github.com/LGUG-jp/netarium-dev/issues/481#issuecomment-7190919933) に従います。修正履歴・検証結果も同 Issue で追跡します。
- **環境別の検証区分と未検証事項・受容リスク（分離管理）**:
  - **非管理者ローカルで完結する検証**: 静的差分レビュー、PHP/PowerShell 構文・ASCII/BOM 検査、公開スナップショット検査、PHP/JS 単体・回帰テスト、型チェック、`npm audit`。
  - **管理者 Windows PowerShell を要する検証**: `tests/full-backup.test.ps1`（NTFS ACL 所有者設定含む）、`tests/deployment-rollback.test.ps1`（実ファイル NTFS ACL 検証含む）。`e14ba81` で実施済み（ただし IIS 操作はモック）。
  - **実環境・CI を要する未検証事項（`e14ba81` 時点でコードのみから確認不能として分離管理）**:
    1. **実 IIS / Windows Server**: 本番 `config/app.php` 実値（`allow_legacy_bcrypt`、`trusted_https_proxies`、`hsts_max_age`、`storage_capacity`）、実 NTFS ACL・DPAPI 復号、`php.exe` と `php-cgi.exe` 両実体の PHP/SQLite 版、FastCGI 並列負荷耐性、リバースプロキシのヘッダ正規化、実 IIS 配備/更新/復元/切戻し。
    2. **実 Linux Docker コンテナ・Docker CI `full`**: 実際にビルド・稼働するコンテナの image ID/digest、`apache2` パッケージ版・`apache2ctl -M`、Linux ファイル所有者・権限モード、OS パッケージ CVE 適用状態。
    3. **実ブラウザ受入**: CSP・XSS 動作、権限境界、高解像度図面変換・64 MiB バックアップ復元の実メモリ挙動。
    4. **GitHub リポジトリ実設定**: Public 側の Branch Protection / Rulesets / PVR 有効状態。
  - **受容済み運用制約（既存仕様）**: HTTP 条件付き運用（閉域・隔離前提の明示受容・記録）、`Ping` 失敗時の 300 文字出力・`127.0.0.0/8` 疎通許可仕様。

### 基準点の更新ルール

- 確認済み基準点 SHA の更新は、**前回の基準点 SHA から新しい候補 SHA までの全差分、呼出元・呼出先、該当する `S01`〜`S08` 領域、および必要なテスト・独立確認の完了後**にのみ行います。
- コード差分レビューや非管理者ローカルテストの完了だけを理由に、未実施の実環境項目（実 IIS、実 Linux コンテナ、実ブラウザ、リポジトリ実設定）やランタイム実体を確認済みへ移してはなりません。未確認範囲はそのまま分離して記録します。

## 障害発生時の復旧手順

公開作業中に異常や失敗が発生した場合は、以下の手順に従って復旧します。
公開リポジトリに対して force-push や既存タグの付け替えを行ってはなりません。

### 通信障害・API エラー時の対処

ワークフローの実行途中で通信障害や GitHub API の一時エラーが発生した場合の対処手順です。

- **失敗原因の確認**：GitHub Actions の失敗通知を確認し、ログから拒否先、HTTP ステータスコード、エラー分類を確認します。
- **Private 公開ワークフローの再開**：GitHub Actions の画面から「Re-run failed jobs（失敗したジョブの再実行）」を実行します。
  手動パラメータの再入力は不要です。
  抽出ジョブ（`candidate`）を再実行した場合は同一の固定ソースから再生成して同名アーティファクト（`release-source-v<version>-<run_id>`）を更新します。
  公開ジョブ（`publish`）のみを再実行した場合は同一実行の既存アーティファクトを再利用して検証と PR 作成を進めます。
- **Public 確定ワークフローの回復**：Public 側の確定ワークフローが失敗した場合は、Actions 画面からワークフローの再実行を行うか、手動の `workflow_dispatch`（入力 `version`）により対象バージョンを指定して実行します。
- **定期調整の非依存**：定期スケジュールによる自動回復は行いません。障害時は手動で再実行を行って回復します。
- **権限拒否やブランチ保護拒否**：設定や要求権限の不足を確認します。ブランチ保護設定を緩和してはなりません。

### 公開資材に不備が見つかった場合

Public PR のレビュー中にコードやドキュメントの不備が見つかった場合の対処手順です。

1. Public 側の該当 Pull Request をマージせずに閉じます（Close）。
2. Private リポジトリ側で修正 PR を作成し、Private `main` へマージします。
3. 修正後の資材は、次の新しいパッチバージョン（例：`v1.0.3`）として Private 側の Release 発行からやり直します。
同一バージョンに対する候補の差し替えやタグの付け替えは行いません。

### マージ後のハッシュ不一致による停止

Public `main` へマージされた内容がマニフェスト全件と一致しない場合、同期エンジンはタグや Release を作成せずに停止します。
この場合、タグを手動で強制作成してはなりません。
Public 側でのコンフリクト解消ミスや意図しないファイルの混入を調査し、Public 側で是正 PR を作成して解消するか、Private 側から新しいバージョンを発行します。

### API 書込みレート制限と安全待機

同期エンジンは、GitHub API のセカンダリレート制限を回避するため、以下の安全機構を備えます。

- **書込み間隔の制御**：書き込み操作は直列に実行し、8 秒以上の間隔を空けます。
- **Blob の再利用と差分集約**：Public base に存在する blob を再利用し、変更した UTF-8 ファイルを 1 回の Tree 作成にまとめます。バイナリは内容単位で重複排除して blob を作成します。
- **レート制限時のバックオフ**：明確なレート制限ヘッダー（`Retry-After`、`x-ratelimit-reset`）を受信した場合に限り、GET および blob、Tree、commit の作成で最大 2 回まで再試行します。1 API 呼出しの再試行待機は累積 120 秒までとします。
- **待機時間の遵守**：`Retry-After` と primary reset 時刻を守れない場合は、待機を切り縮めず安全に停止します。
- **自動再試行の限定**：ref、PR、tag、Release の作成は盲目的に再試行せず、通信障害、権限拒否、保護拒否も自動再試行しません。
- **ログの機密保護**：生の API 応答本文、トークン、要求本文はログへ出力しません。

制限の根拠と待機条件は [GitHub REST API のレート制限](https://docs.github.com/en/rest/using-the-rest-api/rate-limits-for-the-rest-api) を参照してください。

#### #256 初回 Sync の確認記録

失敗 Run `39247467551` は 2026-10-19 11:50:01 UTC に同期処理を開始し、11:52:01 UTC に `POST (403)` で停止しました。
旧ログに拒否先と応答ヘッダーがなく、セカンダリレート制限は疑いであり確定ではありません。
同じ本番 Sync の再実行ではなく、既存成果物と Public の読取りだけで調査しました。

Candidate Run `39245990738` の成果物は、全 416 ファイルのパスと SHA-256 が manifest に一致し、manifest digest は `760f7a771ccfcdd619009bee3fe12b25ae229d6bdae5f2505a362055711e2970` でした。
元 Private SHA は `477f587d002bd8391ba2449e895035a75a3a4d75`、予約 commit は `77d240eb2b64457d033bc9066d40b7127461a449` で、調査時の台帳イベントは空でした。
2026-10-19 12:01 UTC の Public 読取りでは `main` は候補 base の `35345ce53d120f3a2c2835fe34de3e9ba9bc53cc` と一致し、branch は `main` のみ、`v1.0.1` の PR、tag、Release はありませんでした。
これは参照への未反映確認であり、失敗前に参照のない Git object が一切作成されなかったという意味ではありません。
Public base の blob と候補を照合すると 380 ファイルを再利用でき、変更した UTF-8 ファイルは 36 件、新規バイナリは 0 件でした。
実 Candidate と Public の読取り clone を使った隔離スモークでは、Tree、commit、ref、PR の POST 計 4 回で全 416 ファイルの SHA-256 が一致し、ローカル Public `main` と Private 履歴の分離も維持しました。実 Public への書込みは 0 件です。
修正 commit `31eaa803da5fcff53bd2c66adf6a14b489483cbf` を仮想の新 main とした隔離 clone でも、`verifyRecoveryContent` による 2 回抽出と元候補の全件一致を確認しました。
Windows の検証では Git 設定を一時プロセス内だけ `core.autocrlf=false`、`core.eol=lf` として、本番 Ubuntu と改行条件を揃えました。既存の個人設定や候補ファイルは変更していません。
これらは隔離検証であり、実 App による本番 Sync の成功や元の 403 原因の確定を意味しません。

### 機密情報漏洩時の緊急対処

万一、公開リポジトリに機密情報（秘密鍵、トークン、未公開の脆弱性情報等）を誤って push してしまった場合の初動対応です。
コミットの削除やリポジトリの履歴書き換えだけでは、漏洩を取り消せません。

1. **公開の即時停止**：Public リポジトリを直ちに一時非公開（Private 化）するか、削除して外部からのアクセスとクローンを遮断します。
2. **資格情報の即時失効**：漏洩した API キー、トークン、秘密鍵、パスワードを直ちに失効（Revoke）させ、新しい資格情報へローテーションします。
3. **影響調査と報告**：アクセスログを確認して情報漏洩の影響範囲を特定し、関係者への報告とインシデント対応を実施します。

## 現時点の検証状態と前提条件

本リリース自動化機構の導入にあたり実施した検証と、現時点での未検証事項を明確に区別して記録します。

### 実施済みの検証

- **イベント駆動再設計の隔離テスト**：Private 側の `node --test tests/release-sync.test.mjs tests/release-control.test.mjs` は 95 件、Public 確定処理と公開抽出の `node --test tests/release-finalize.test.mjs tests/export-public-snapshot.test.mjs` は 83 件成功しました。PR 作成の冪等性、人手マージ後の報告、旧版の PR 作成拒否、独立抽出、確定処理の部分失敗からの再開、既存タグ・Release の不一致拒否、最新版の逆行防止を含みます。旧定期実行型の 197 件は参考記録です。
- **確定 CLI のスモーク**：実際の `release-finalize.mjs` を読取り専用の模擬 GitHub API に接続して起動し、リリースに無関係な main push は 1 回の読取りだけで終了コード 0、API の 403 拒否ではトークンを出力せず終了コード 1になることを確認しました。
- **静的確認と安全性レビュー**：関連 JavaScript（`scripts/release-control.mjs`、`scripts/release-sync.mjs`、`scripts/release-finalize.mjs`）の構文、ワークフロー定義のジョブ分離、および Public 側の内蔵 `GITHUB_TOKEN` の最小権限設定（`contents: write`、`pull-requests: read`）を静的に確認しました。
- **実環境での検証実績**：v1.0.2 の初回配布では、Private Release Publish から Public PR 作成、管理者の Approve、PR マージまで完了しましたが、通常の Merge Commit により Squash Merge 前提の確定検証で停止しました。その後、Public のマージ設定を修正し、v1.1.0 までにタグ・Release の確定を完了しました。

### リリース受入方針

検証用 GitHub リポジトリ（sandbox）の新設とそこでの通し試験は行いません。
既存の隔離テスト、dry-run、および CI の検証結果を根拠とし、実際の発行をもって段階的な実運用受入として扱います。
v1.0.2 以降で確認された App 認証、PR 作成、レビュー強制、および v1.1.0 で確認された Squash Merge による確定ワークフローの動作、タグ、Release、GHCR パッケージ公開（linux/amd64 固定タグ、匿名 pull）の実績を引き継ぎます。
準備作業では、本番 Public への直接書き込み、タグ作成、および GHCR への手動 push は行いません。

| 段階 | 実施内容と受入条件 | 承認の境界 |
| --- | --- | --- |
| Private 実装レビュー | リリース準備 PR を、隔離テスト、dry-run、CI、文書と照合してレビューする | PR 作成はマージ承認ではない |
| マージ後の準備 | 準備 PR のマージ後、固定 SHA を検査用 workflow に指定し、公開候補の検査と書込みゼロを確認する | dry-run は公開承認を代替しない |
| Private リリース公開 | Private `main` の祖先コミットを指す注釈付きタグで正式 GitHub Release を公開する。これが同期ワークフロー（`release-publish.yml`）の唯一の起動トリガーとなる | **正式 Release 公開が公開プロセスの起点** |
| Public PR の作成と待機 | ワークフローが起動し、Private タグ・祖先検証、スナップショット生成と検査、Docker 全段検証、独立照合、Public ブランチ保護確認を経て PR を作成し、`review-pending` 状態で待機する | 自動実行（Public ブランチ保護でガード） |
| Public PR の受入とマージ | 専用 App が PR 作成者であること、管理者の承認が必須レビューに数えられること、CI 合格、差分、保護を確認して Approve し、人手で Squash Merge を実施する | **管理者の手動マージにより確定プロセスへ移行** |
| 公開版確定 | Public 確定ワークフロー（`release-finalize.yml`）がマージ push を受けて自動起動し、PR 検証、注釈付きタグ作成、GitHub Release 発行、Latest 更新、作業ブランチ削除を完了する | **注釈付きタグおよび Release 発行により完了** |
| GHCR 公開確認 | GitHub Packages 上で対象バージョンのパッケージの可視性が Public に設定されていること、および認証なしで匿名 pull 可能であることを確認する | **公開後の運用確認項目** |

### リリースの前提条件と準備作業

本イベント駆動同期によるリリースを実施するにあたり、以下の手動設定および前提条件を確認します。
1. **Public マージ設定の Squash Merge 専用化**：
   - **理由**：確定スクリプト（`release-finalize.mjs`）は、Public PR が単一の親を持つ Squash Merge でマージされていることを検証します。
   - **事前設定**：Public リポジトリ（`LGUG-jp/netarium`）の設定画面（Settings → General → Pull Requests）において、Allow merge commits: 無効、Allow squash merging: 有効、Allow rebase merging: 無効、Allow auto-merge: 有効 に変更済みであることを確認します。
2. **workflow 更新権限の一時的な有効化と配布後の設定戻し**：
   - **理由**：確定ワークフローに修正やジョブ追加がある場合、公開先 workflow の更新を含みます（v1.1.0 で `publish-image` ジョブを追加）。
   - **設定方針**：workflow に変更がある場合は、公開前に `RELEASE_WORKFLOW_UPDATE` を `true` とし、専用 App の `workflows: write` 権限が利用可能であることを確認します。配布後に `false`（または未設定）へ戻します。workflow に変更がない配布では不要です。
3. **マージ時の確定ワークフロー起動契機**：
   - **理由**：Public `main` 上にはすでに `release-finalize.yml` が存在します。Squash Merge による push コミットを受けて自動起動します。
   - **万一の対処**：万一起動や実行に失敗した場合は、ワークフローの再実行、または手動の `workflow_dispatch`（入力 `version=<対象版>`）により回復できます。
4. **Public 側 Actions 設定の確認**：
   - Public リポジトリで GitHub Actions が有効化されていることを確認します。
   - Public リポジトリの Actions ワークフロー権限設定において、ジョブレベルの書き込み権限が許可されていることを確認します（確定ジョブが `contents: write` を要求するため）。
5. **GHCR パッケージ公開設定の確認計画**：
   - リリース公開後、GitHub Packages の `netarium` パッケージ管理画面で可視性（Visibility）が Public になっているか確認し、初回公開時に未設定の場合は Public に変更します。
   - クライアント端末から `docker compose -f compose.image.yaml pull` を認証なし（匿名）で実行できることを確認します。

本作業のレビュー可能化は、本番 Public への書き込み、Private/Public PR のマージ、タグ・Release 作成、実運用トークン設定の実施承認ではありません。
本番公開は、上記の準備と各段階の条件が揃うまで待機します。
## 歴史的経緯

本節は、過去のリリース基準および移行期・リポジトリ分離時に策定した計画と実績を記録した歴史的記録です。

### v1.5.2 の固定コミット検証

版番号と文書を更新する PR では、変更に直接対応する Web／完全 ZIP 回帰、ラック・棚板・機器詳細・印刷の関連回帰、実 HTTP による版表示・起動確認、既存の Lightweight CI を確認します。
最終的な PHP・JavaScript 全件回帰、Docker CI の `full`、Private release dry-run は、この PR を人間がマージした後の Private `main` の固定 40 桁 SHA に対して実施します。
PR の成功や過去版の受入を、その固定 SHA の全件成功として扱いません。
結果はリリース管理 Issue と PR に、対象 SHA・環境・実行コマンド・結果・未実施事項を記録します。

| 対象 | 固定 SHA での確認方法・合格条件 |
| --- | --- |
| PHP・JavaScript 全件 | `php tests/regression_test.php`、`node --test tests/*.test.mjs`。失敗・SKIP と環境依存の未確認を区別する |
| ラック・棚板・個票導線・印刷改善 | 空き U 範囲選択のマウス解放時自動確定（複数 U・左右全幅・ハーフ幅、タッチ／キーボード維持）、ラック搭載・棚板設定の 2 ペイン UI と共通機器選択／新規登録（種別フィルタ、候補重ね表示と内部スクロール、初期名追従、棚板の保存確定後の連続追加・種別アイコン最大 8 台＋残数表示）、機器詳細パネルの「個票を開く」（全ビュー共通・未適用変更保護・閲覧権限維持）、論理・物理ビュー機器名の 13px クリップ表示と全文ツールチップ、ラック印刷の名称折り返し・文字サイズ調整（12／11／10px）と棚板明細の維持を確認する |
| Web／完全 ZIP | [テストガイド](../tests/README.md#公開タグ実プログラムのバックアップ互換性smoke)に従い、未変更の Public v1.2.0 実資材を指定して Web 復元、`php tests/full-backup.test.php`、`php tests/docker-backup-runners.test.php`、`powershell -NoProfile -ExecutionPolicy Bypass -File tests/full-backup.test.ps1` を確認。形式 1・スキーマ 23 の往復、元データ不変、不正採番・逆方向・破損拒否を確認する |
| v1.5.1 → v1.5.2 互換 | DB スキーマ 23 からの構造変更がないことを前提に、`v1.5.1`（スキーマ 23）以前で取得した Web／完全 ZIP を `v1.5.2` へ順方向復元できること、および `v1.5.2` で取得した両 ZIP を `v1.5.1` 以前へ逆方向復元しようとした場合に `BackupCompatibilityPolicy` で安全に拒否されることを確認する |
| 限定型チェック | 開発正本で `npm run typecheck` を実行し、既存検査対象モジュール（`link-route-data.js`、`manual-link-route.js`、`resource-save.js` 境界契約）および型契約テストに型エラーがないことを確認する。本番配信資材に Node.js/TypeScript が不要であることを確認する |
| IIS | PHP・配備スクリプト自体に差分がない範囲では `v1.5.0`／`v1.5.1` の配備境界実績を根拠としつつ、必要に応じて [配備試験ガイド](deployment-testing.md)の専用 Site／Pool で通常更新・版表示・health・復元・切戻しを確認し、実施範囲と未確認事項を記録する |
| Docker | 同じ SHA の Docker CI `full` で起動・永続化・完全復元・更新／復旧・公開スナップショット build を確認。必要に応じて独立 Compose プロジェクト／Volume で正式 `v1.5.1` イメージからローカル候補へ更新し、未公開の `1.5.2` GHCR タグは使わない |
| 実ブラウザ | 人がラック空き U のドラッグ確定、ラック搭載・棚板設定 2 ペインでの検索・種別フィルタ・新規登録・連続追加、棚板ブロックの種別アイコン表示、右パネル「個票を開く」「リンクをコピー」の横並びと未適用変更確認、論理・物理ビュー機器名の表示とツールチップ、ラック印刷プレビューと紙／PDF 出力を操作し、PC／狭幅の表示、ヘルプ案内との一致、CSP／XSS を確認する |
| 公開資材 | Private release dry-run に `version=1.5.2` と固定 SHA を指定。二重抽出・全ハッシュ・PHP／PowerShell／辞書・内部参照／相対リンク検査を確認。`v1.5.2` ノートと変更履歴、`README.md`、`CONTRIBUTING.md` に内部 URL・Issue／PR 番号・監査情報がなく、第三者権利表示と画像内容に問題がないことを目視する |
| ランタイム | 候補 image ID／digest、PHP の CLI／Web SAPI、SQLite（PDO／sqlite3）、OpenSSL、GD、libzip、Apache／IIS、OS パッケージを実体から採取。公式更新情報と脆弱性スキャンで該当性・修正版・残余リスクを記録する。最低動作版や可変 `php:8.5-apache` タグだけで安全と判定しない |

Docker CI は Actions の実行 ref が上記 SHA を指すことを確認して起動し、ログの `Record verified source` と照合します。
Private release dry-run は `main` から起動し、入力 `private_sha` に同じ SHA を指定します。
候補を変更した場合は、その差分の影響する検証と候補抽出を更新します。
既存のセキュリティ差分レビューと各機能 PR の結果は、対象コミットからの差分が当該経路に影響しない範囲で再利用します。
v1.5.0／v1.5.1 の IIS／Docker 受入実績は未変更の配備境界およびスキーマ 23 の根拠であり、v1.5.2 の固定 SHA に対する公開資材・UI 改善・逆方向復元拒否等の確認の代わりにはしません。

### v1.5.1 の固定コミット検証

以下は `v1.5.1`（DB スキーマ 23 維持）公開時に定めた固定コミット検証基準の記録です。

| 対象 | v1.5.1 固定 SHA での確認方法・合格条件 |
| --- | --- |
| PHP・JavaScript 全件 | `php tests/regression_test.php`、`node --test tests/*.test.mjs`。失敗・SKIP と環境依存の未確認を区別する |
| 接続モード改善 | 接続モード中の空白ドラッグ／Shift+ドラッグによるパン、接続元固定 ON/OFF の維持、`pointerup`／`pointercancel` 後の継続と直後のクリック抑止、機器・ラック・接続線・経路編集・メモ・操作要素上でのパン非開始、および利用ガイド（`public/help-canvas.html`）との整合を確認する |
| Web／完全 ZIP | [テストガイド](../tests/README.md#公開タグ実プログラムのバックアップ互換性smoke)に従い、未変更の Public v1.2.0 実資材を指定して Web 復元、`php tests/full-backup.test.php`、`php tests/docker-backup-runners.test.php`、`powershell -NoProfile -ExecutionPolicy Bypass -File tests/full-backup.test.ps1` を確認。形式 1・スキーマ 23 の往復、元データ不変、不正採番・逆方向・破損拒否を確認する |
| v1.5.0 → v1.5.1 互換 | DB スキーマ 23 からの構造変更がないことを前提に、`v1.5.0`（スキーマ 23）で取得した Web／完全 ZIP を `v1.5.1` へ順方向復元できること、および `v1.5.1` で取得した両 ZIP を `v1.5.0` 以前へ逆方向復元しようとした場合に `BackupCompatibilityPolicy` で安全に拒否されることを確認する |
| 限定型チェック | 開発正本で `npm run typecheck` を実行し、既存検査対象モジュール（`link-route-data.js`、`manual-link-route.js`、`resource-save.js` 境界契約）および型契約テストに型エラーがないことを確認する。本番配信資材に Node.js/TypeScript が不要であることを確認する |
| IIS | PHP・配備スクリプト自体に差分がない範囲では `v1.5.0` の配備境界実績を根拠としつつ、必要に応じて [配備試験ガイド](deployment-testing.md)の専用 Site／Pool で通常更新・版表示・health・復元・切戻しを確認し、実施範囲と未確認事項を記録する |
| Docker | 同じ SHA の Docker CI `full` で起動・永続化・完全復元・更新／復旧・公開スナップショット build を確認。必要に応じて独立 Compose プロジェクト／Volume で正式 `v1.5.0` イメージからローカル候補へ更新し、未公開の `1.5.1` GHCR タグは使わない |
| 実ブラウザ | 人が接続モードで「接続元選択 → 空白ドラッグで移動 → 離れた接続先選択」「接続元固定 ON/OFF」「ズーム・全体表示後の接続継続」「既存要素上でのドラッグ非競合」を操作し、PC／狭幅の表示、ヘルプ案内との一致、CSP／XSS を確認する |
| 公開資材 | Private release dry-run に `version=1.5.1` と固定 SHA を指定。二重抽出・全ハッシュ・PHP／PowerShell／辞書・内部参照／相対リンク検査を確認。`v1.5.1` ノートと変更履歴、`README.md`、`CONTRIBUTING.md` に内部 URL・Issue／PR 番号・監査情報がなく、第三者権利表示と画像内容に問題がないことを目視する |
| ランタイム | 候補 image ID／digest、PHP の CLI／Web SAPI、SQLite（PDO／sqlite3）、OpenSSL、GD、libzip、Apache／IIS、OS パッケージを実体から採取。公式更新情報と脆弱性スキャンで該当性・修正版・残余リスクを記録する。最低動作版や可変 `php:8.5-apache` タグだけで安全と判定しない |

### v1.5.0 の固定コミット検証

以下は `v1.5.0`（DB スキーマ 23）公開時に定めた固定コミット検証基準の記録です。

| 対象 | v1.5.0 固定 SHA での確認方法・合格条件 |
| --- | --- |
| PHP・JavaScript 全件 | `php tests/regression_test.php`、`node --test tests/*.test.mjs`。失敗・SKIP と環境依存の未確認を区別する |
| Web／完全 ZIP | [テストガイド](../tests/README.md#公開タグ実プログラムのバックアップ互換性smoke)に従い、未変更の Public v1.2.0 実資材を指定して Web 復元、`php tests/full-backup.test.php`、`php tests/docker-backup-runners.test.php`、`powershell -NoProfile -ExecutionPolicy Bypass -File tests/full-backup.test.ps1` を確認。形式 1・スキーマ 23 の往復、元データ不変、不正採番・逆方向・破損拒否を確認する |
| v1.4.0 → v1.5.0 | 正式 v1.4.0／スキーマ 22 の独立環境に合成利用者・機器・ラック・棚板・配置・画像・フロア図面を作成し、更新前の値・画像ハッシュ・利用者／採番状態を記録。既存更新スクリプトで 22 → 23 と移行し、旧行・旧列保持、図面の `rotation = 0.0` 初期化、`integrity_check = ok`、`foreign_key_check` 空を確認する |
| 直前版の復元 | 上記の未変更 v1.4.0 実プログラムで Web／完全 ZIP を取得し、別の v1.5.0 環境へ復元。Web は構成と既存画像参照・利用者／セッション維持、完全 ZIP は DB・画像実体・利用者復帰とセッション失効を確認。v1.2.0 自動回帰や現行コードの旧スキーマ fixture と別に記録する |
| 図面回転・不透明度 | 中心基準の 0.1° 回転（左右アイコン微調整、小数第 1 位までの入力、0 入力で水平復帰）、目盛り付き不透明度スライダーと数値入力（10〜100%）。回転後の四隅ハンドル、ドラッグ移動、拡大縮小、全体表示、印刷プレビューが同一座標系で正しく動作し、自動保存と競合制御が維持されることを確認する |
| 個票削除・Config 切替 | 機器個票からの直接完全削除（全ビュー配置・接続確認、保存競合保護）、Config 管理での「前へ」「次へ」による台帳順移動（未保存変更ガード、保存中・削除中の移動抑止）を確認する |
| 限定型チェック | 開発正本で `npm run typecheck` を実行し、本体検査対象の 2 モジュール（`link-route-data.js`、`manual-link-route.js`）、保存境界の型契約（`resource-save.js` の公開関数注釈と `tests/types/resource-save-contract.js`）、および接続経路の型契約テストに型エラーがないことを確認する。本番配信資材に Node.js/TypeScript が不要であることを確認する |
| 権限制御 | 管理者と閲覧者でログインして確認。閲覧者は IPAM を参照できるが、IPAM 編集、Ping 実行、CSV 取込、変更履歴、Config、利用者管理の API は拒否。停止／削除 → 再有効化でも旧 Cookie は 401、新規ログインは成功する |
| IIS | [配備試験ガイド](deployment-testing.md)の専用 Site／Pool と合成データで、v1.4.0 からの通常更新、更新失敗時の旧プログラム・DB・画像・設定の一括切戻し、起動・ログイン・health・Web／完全復元を確認。実効 ACL、TLS／Cookie、全 FastCGI worker と OPcache の反映を確認する |
| Docker | 同じ SHA の Docker CI `full` で起動・永続化・完全復元・更新／復旧・公開スナップショット build を確認。加えて独立 Compose プロジェクト／Volume で正式 v1.4.0 イメージからローカル候補へ更新し、旧データ保持・事前完全 ZIP・health・失敗切戻し・空 Volume 復旧を確認。未公開の `1.5.0` GHCR タグは使わない |
| 実ブラウザ | 人が管理者／閲覧者でフロア図面回転・不透明度入力、機器個票削除、Config 切替、印刷プレビューを操作。PC／狭幅の表示、入力保持、CSP／XSS を確認する |
| 公開資材 | Private release dry-run に `version=1.5.0` と固定 SHA を指定。二重抽出・全ハッシュ・PHP／PowerShell／辞書・内部参照／相対リンク検査を確認。v1.5.0 ノートと変更履歴に内部 URL・Issue／PR 番号・監査情報がなく、画像に秘密・実データがないことを目視する |
| ランタイム | 候補 image ID／digest、PHP の CLI／Web SAPI、SQLite（PDO／sqlite3）、OpenSSL、GD、libzip、Apache／IIS、OS パッケージを実体から採取。公式更新情報と脆弱性スキャンで該当性・修正版・残余リスクを記録する。最低動作版や可変 `php:8.5-apache` タグだけで安全と判定しない |

### v1.0.0 リポジトリ分離と正式公開実績（#217）

2026 年 10 月 18 日、Issue #217 に基づき、開発用 Private リポジトリと配布用 Public リポジトリの分離および `v1.0.0` の正式公開を完了しました。

- **Private 開発正本**：`LGUG-jp/netarium` を `LGUG-jp/netarium-dev` へ改名し、Private 設定、Issue、PR、および過去のタグを維持しました。
- **Public 配布正本**：新規の空リポジトリとして `LGUG-jp/netarium` を Public で開設しました。
- **非公開脆弱性報告（PVR）**：Public リポジトリ開設直後、初回コード push より前に Private Vulnerability Reporting を有効化しました。
- **抽出元 Private コミット SHA**：`87f577c7e20535567e20d69786a84599736b72ad`
- **台帳保管コミット SHA**：`d8bec45749298e096417537b02c0199e1ee10787`
- **マニフェストハッシュ**：`84fc1b18455f066608aa74992bc979f1bd9165d0ea8dbeb54c0988c072753460`（`public-snapshot-sha256.txt`、計 414 ファイル）
- **Public 初期コミット SHA**：`35345ce53d120f3a2c2835fe34de3e9ba9bc53cc`（Private 履歴を含まない新規コミット）
- **公開タグ**：`v1.0.0`（タグオブジェクト SHA：`c63a389518ac1858a4aa3d975c9116bd8aad5d29`）
- **ブランチ保護**：初回 push 完了直後に Public `main` に対してレビュー必須（1 件）、force-push 禁止、削除禁止を設定しました。

### 過去の判定ゲート実績（G0′〜G3）

`v1.0.0` の公開にあたっては、以下の判定ゲートを経て検証を実施しました。

- **G0′（コード・回帰品質）**：PHP 構文検査、JavaScript 回帰テスト、および PHP 統合回帰テストにより正式 PASS。
- **G1（実機受入）**：Windows Server および IIS 10.0 上での実機受入試験（Issue #72）により正式 PASS。
- **G2（セキュリティ総合監査）**：OWASP ASVS 基準に基づくセキュリティ監査（Issue #132）を実施し、残余リスクを合意の上で正式 PASS。
- **G3（公開準備）**：Issue #217 にてスナップショット抽出と権利確認を実施。Issue #254 により NCSC 辞書本文を除外し、PWDB 3,000 件辞書を維持する構成を確定して公開準備を完了。

### v0.3.0 から v1.0.0 までの計画（#109）

初期受入基準版（`v0.3.0`）から `v1.0.0` への移行期には、新機能追加を停止し、受入試験で見つかった不具合の修正と運用の安定化を優先しました。

- `v0.3.0` 候補の準備（Phase 1）：配備、更新、運用文書、および自動検証を整備。
- `v0.3.0` 受入基準版の固定（Phase 2）：レビューおよびマージ後にコミット SHA を確認し、注釈付きタグを付与。
- `v0.3.x` 修正版：実機受入中のブロッカー修正が発生した場合にのみ限定的に発行。
- `v1.0.0` 正式版（Phase 4）：実機受入、セキュリティ監査、および運用整合を確認した上で正式公開を完了。

## DB スキーマ方針

本番稼働前はスキーマの再設計と DB 再構築を許容して運用してきました。
本番稼働開始（`v1.0.0` 公開）後は、データの保全を最優先とし、原則として順方向のマイグレーションを用意します。

スキーマ変更を伴う修正を行う場合は、Issue および Pull Request に以下を記録します。

- 変更理由
- 影響を受けるテーブルおよびカラム
- 移行スクリプトおよび検証手順
- バックアップ互換性（`BackupCompatibilityPolicy`）への影響と必要なデータ変換処理
