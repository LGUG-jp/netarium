# Netarium開発ガイド

開発環境、変更に応じた確認、回帰テストと性能評価の実行手順です。現在の構造は[アーキテクチャ](architecture.md)を参照してください。

## 必要な環境

- ローカル開発・互換性確認の最低版: PHP 8.5.5 以上、SQLite Library 3.51.3 以上
- Git
- Node.js（JavaScript 単体テスト・公開スナップショット検証・限定型チェック実行時）

実行時に必要な PHP 拡張は [プロジェクト README](../README.md) を参照してください。アプリケーションの公開ルートはリポジトリルートではなく `public/` です。

ローカルの最低版は配備時の採用基準ではありません。配備確認には、[Windows / IIS の前提条件](deployment.md#前提条件)または [Docker / Linux の前提条件](deployment-docker.md#前提条件)を満たす環境を使ってください。

## 開発データ

- 実在の機器名、IPアドレス、シリアル番号、管理番号を使用しないでください。
- 開発用DBは `data/db/data.sqlite` として生成してください。`config/app.php` または `NETARIUM_STORAGE_DIR` で別の隔離領域を指定できます。
- フロア図面には架空または公開可能な画像を使用してください。
- `config/app.php`、`data/`、バックアップ、ログを Git へ追加しないでください。

Git へ追加しないデータと生成物は、[コントリビューションガイド](../CONTRIBUTING.md)に従います。

## 変更手順

1. [コントリビューションガイド](../CONTRIBUTING.md)に従い、必要な場合は `.github/ISSUE_TEMPLATE` のテンプレートから GitHub Issue を作成します。要求仕様（What）と実装方針（How）の区別や仕様策定の粒度は、変更規模・影響範囲・リスクに応じて調整します。
2. `main` を最新化します。
3. [コントリビューションガイド](../CONTRIBUTING.md)に従って作業ブランチを作成します。
4. 実装と変更に応じた確認を行います。コードや配信設定を変更する際は、変更パスに対応する [品質不変条件チェックリスト](quality-invariants.md) の該当節を確認します。
5. 継続して維持すべき仕様の変更は既存の正本文書や `CHANGELOG.md` へ反映します。将来の設計や互換性へ影響する判断はPull Requestに理由と制約を記録します。
6. Pull Request を作成します。関連 Issue の記載とレビュー方針は [コントリビューションガイド](../CONTRIBUTING.md)に従います。

## 変更に応じた確認

変更種別に応じて、次の確認を行います。複数の種別に該当する場合は、該当する確認を組み合わせます。実施できない確認や人手による確認が必要な事項がある場合は、その内容と理由を Pull Request へ記載します。

- **コードを変更した場合**: 変更箇所に対応する構文確認と動作・回帰テストを行います。全件実行のタイミングと再実行の判断は「[確認の範囲と再実行](#確認の範囲と再実行)」に従います。
- **画面を変更した場合**: 人による実ブラウザでの表示・操作・レイアウト・操作感の確認を前提とします。AI による日常的な実装・修正ではブラウザの起動、UI 操作、スクリーンショット取得、Headless Browser（Chromium 等）による検証を必須とせず、コードベースの確認（構文確認、差分確認、直接関係するテスト）にとどめ、確認が必要な画面や操作を Pull Request へ未確認事項として引き継ぎます。
- **IIS、PHP ランタイム、配備処理・設定を変更した場合**: 検証環境で変更した設定と関連する動作を確認します。通常の PHP コード変更だけで毎回 IIS 配備を行うものではありません。配備の統合確認は「[配備スクリプトの確認](#配備スクリプトの確認)」、公開範囲と初回起動は [配備ガイド](deployment.md) に従います。
- **文書を変更した場合**: 参照先、記述、バージョン表記、リンク・アンカー、差分の整合性を確認します。公開対象文書や抽出ルールに影響する場合は公開スナップショット検査も確認します。
- **容量制限を変更した場合**: 登録、出力、復元の上限直前・一致・超過を合成データで確認し、旧図面・新図面・ZIP・展開物・自動退避の共存容量を確認します。

次は動作に関係する変更で確認対象となる主な観点です。変更していない領域を一律に手作業で確認する必要はありません。

- PHP ファイルの構文エラーがない
- ログイン、ログアウト、セッション期限が動作する
- admin と viewer の権限制御が一致する
- 読み込み、保存、リビジョン競合が動作する
- 機器、ビュー、配置、接続・ポートを保存できる
- Ping、CSV、図面、品質診断が動作する
- バックアップの出力、検証、復元が動作する
- `data/`、`src/`、`templates/`、`config/`、`scripts/` へ HTTP で直接アクセスできない

### 確認の範囲と再実行

**通常の機能追加・不具合修正は、変更箇所と直接影響する経路の確認を基本とし、PR 提出や commit のたびの全件回帰は必須にしません。**
全件回帰や実環境での入念な確認は、コア改修、影響が広い変更、影響範囲を特定できない変更、リリース判定に合わせて行います。
変更行数や実行時間だけで検証範囲を決めず、壊れた場合の影響と呼出元・共有処理への波及を判断します。

| 変更区分 | ローカルで行う確認 | 広範囲の検証を行う条件 |
| --- | --- | --- |
| 文書のみ | 差分、記述、リンク・アンカー・コマンド例の整合性 | 実装を変えない限り、動作確認・全件回帰は行わない |
| 通常の機能追加・限定的な不具合修正 | 変更ファイルの構文、直接関係するテスト、対象経路の短い動作確認 | 共有処理への波及や対象外の不具合が判明した場合に範囲を広げる |
| コア改修・広範な変更 | 対象経路と失敗条件を重点確認し、影響する言語・領域の回帰を全件実行 | 無関係な言語・配備環境まで一律に広げず、複数領域へ波及する場合は組み合わせる |
| リリース判定 | 固定した候補で PHP・JavaScript の全件回帰、適用対象の CI、公開前検査を確認 | 実ブラウザ、配備・更新・復元、互換性・性能・セキュリティの必要な受入を [変更履歴](../CHANGELOG.md) に従って確認 |

コアには、認証・認可・セッション、共通 API、DB スキーマ・移行、保存キュー・リビジョン競合・採番、CSV 取込・バックアップ復元によるデータ更新、配備・更新・ロールバック・公開処理、共通状態管理・テスト基盤を含みます。
これらの動作契約を変える場合は通常の表示変更として扱いません。
一方、これらを呼び出す画面の表示だけを変え、保存や権限の契約に影響しない場合は、直接関係する経路の確認から始めます。

通常の変更は、次の順で確認します。

1. 変更箇所の呼出元と依存先を確認し、壊れ得る動作と必要なテストを選びます。起動処理・import・イベント登録を変える場合は起動テスト（`tests/main-init.test.mjs`）を最初の対象に含めます。
2. 変更ファイルの構文、対象テスト、変更した経路の動作を確認します。画面表示は既存の DOM 代替を利用できますが、実ブラウザの見た目・操作感を検証したとは扱いません。
3. 対象外の失敗や共通基盤への波及が見つかった場合に、関連スイート、必要なら全件へ広げます。PHP の `tests/regression_test.php` と `scripts/run-tests.ps1` はスイート指定に対応していないため、対象確認の代わりに毎回全件を起動せず、既存の個別実行コマンドや隔離環境の対象操作を使います。
4. 選んだ経路の確認が完了したら、安心のためだけに無関係なテストや追加のスモークを重ねません。既存テストで不足する重要な境界・失敗条件や不具合の再発条件には回帰テストを追加しますが、機能追加ごとの恒久テストの件数目標は設けません。

失敗時は、ログから実装・テスト・環境のどこに原因があるかを確認してから対応します。
修正後は失敗したテストと直接影響する周辺を再実行し、コアへの波及がない import 漏れや局所修正だけで全件をやり直しません。
原因を調べず合格するまで再実行したり、期待値の緩和で失敗を消したりしません。

前回合格した関連コード・依存関係・実行環境・データ条件が変わっていなければ、対象コミットと実行範囲を明示して結果を再利用できます。
関連条件が変わった部分や、合格結果のない部分は今回確認します。
ベンチマークは対象処理・計測条件・生成データを変更した場合に、影響するプロファイルを再測定します。
配備変更の統合確認は「[配備スクリプトの確認](#配備スクリプトの確認)」に従い、途中の局所修正では影響する手順を優先します。

AI の通常作業に実ブラウザの起動、UI 操作、スクリーンショット、Headless Browser の検証は含めず、人による確認が必要な画面・操作を引き継ぎます。
実環境での受入や性能測定を廃止する方針ではなく、必要なタイミングで人または明示的に委任された AI が実施します。

PR または完了報告には、確認した範囲と選定理由、実行コマンド・結果、再利用した結果の対象コミットや CI URL、未実施・未確認の範囲を短く記載します。
通常変更で本方針に従って全件を省略するための個別承認や別帳票は不要です。
未実施を合格扱いせず、実行した CI に失敗があれば原因と対応を確認し、未解決のまま検証完了とはしません。

### ローカルとCIの役割分担

ローカルは短いフィードバックと変更経路の確認、CI は統一環境での共通検査を担当します。
CI で同じ検証を行う場合は、早期の原因切り分けや環境差の確認が必要な場合を除き、ローカルでの重複実行を必須にしません。

| 検証 | ローカル | 現行の CI |
| --- | --- | --- |
| 秘密情報の検出 | リリース前に `gitleaks dir --redact=100 .` で未追跡ファイルを含む作業ツリーを確認 | 同 `checks` ジョブが開発正本の PR・`main` への push に含まれるコミットを検査 |
| PHP 構文 | 変更した PHP ファイルを確認。PHP 未変更なら原則不要 | [Lightweight CI](../.github/workflows/php-syntax-check.yml) の `checks` ジョブが全 PHP ファイルの構文を確認 |
| PowerShell 構文・文字コード | 変更したスクリプトの構文・ASCII/BOM 条件を確認。未変更なら原則不要 | 同 `checks` ジョブが `scripts/*.ps1` の ASCII および BOM を検査。PowerShell の構文や動作までは保証しない |
| 公開スナップショット・リリース安全性 | 公開資材や抽出ルール、公開処理の変更時に確認。無関係な機能変更では重複実行不要 | 同 `checks` ジョブが Docker を起動せずに公開スナップショットの抽出可能性を検証し、開発正本でのみ外部資格情報なしで安全境界テスト 4 ファイルを実行 |
| JavaScript | 通常は対象ファイルを明示したテストと関連する起動・結合確認 | アプリの JavaScript 全件や対象機能のテストを一律に実行する CI はないため、CI 成功だけで代替しない |
| JavaScript 限定型チェック | 開発正本で `npm ci --ignore-scripts --no-audit --no-fund` 後に `npm run typecheck`。独立 2 モジュールの本体と、保存境界を含む型契約検証。`resource-save.js` 本体全体は未検査 | 同 `checks` ジョブが開発正本限定で依存導入と型チェックを実行。公開側ではスキップ |
| PHP API 回帰 | 通常は対象経路、コア改修・リリース判定は必要な全件回帰 | 軽量 CI や Docker CI を PHP API 全件回帰の代わりにしない |
| Docker 統合 | Docker・配備・実行環境依存の変更時に必要な経路を確認。通常の画面変更ではローカル再現不要 | [Docker CI](../.github/workflows/docker-poc.yml) が手動起動またはリリース公開ワークフロー（`release-publish.yml`）からの呼び出しで全段（`full`）を検証。PR では自動起動しない |

起動条件と実行範囲の正本は workflow 定義です。
Lightweight CI（`.github/workflows/php-syntax-check.yml`）は `main` への push とすべての Pull Request で実行されます。
PR の変更内容を問わず一律に `checks` の 1 ジョブで実行し、concurrency 設定により同一 PR の古い run のみ自動キャンセルして、`main` への push はキャンセルせずに完了させます。
Docker 検証（`.github/workflows/docker-poc.yml`）は PR では起動せず、手動実行またはリリース公開時のゲートとして全段（`full`）を実行します。
ローカルの commit だけでは Actions は起動せず、PR 作成や PR ブランチへの push に応じて実行されます。
文書変更で CI が起動しても、それを理由にローカルで同じ検査を追加実行しません。
CI に任せた検証は対象コミットと実行結果を確認し、未起動・スキップ・実行中を成功とみなしません。
workflow の変更時はこの表も更新します。

Gitleaks は検出値を伏せて出力し、検出が残ると `checks` を失敗させます。
CI はバージョンを固定した Gitleaks の標準ルールを使い、PR のベースコミットまたは `main` の push 前のコミットにある `.gitleaksignore` から、完全なコミット SHA 付きの項目だけを適用します。
検査対象のコミットが追加・変更した設定や除外は、その検査には反映しません。
`.gitleaksignore` には、誤検知と確認したフィンガープリントだけを登録してください。コミット SHA のない項目はローカルの作業ツリースキャン用です。行番号に依存するため、対象行を変更したときは見直してください。

### CI ワークフローの実行範囲と検証段階

Netarium の CI は、PR 時の軽量検査とリリース時の全段検証を分離しています。

- **軽量 CI（`.github/workflows/php-syntax-check.yml` / `checks`）**:
  1. 開発正本の PR はベースから PR 先端まで、`main` への push は更新前から更新後までのコミットを Gitleaks で検査
  2. 全 PHP ファイルの構文検査（`php -l`）
  3. 配備用 PowerShell スクリプト（`scripts/*.ps1`）の ASCII および BOM 検査
  4. Docker を起動しない公開スナップショットの抽出可能性検査（`scripts/export-public-snapshot.mjs`）
  5. 外部資格情報を持たない隔離環境でのリリース安全性検査（開発正本限定で `tests/export-public-snapshot.test.mjs`、`tests/release-sync.test.mjs`、`tests/release-control.test.mjs`、`tests/release-finalize.test.mjs`）
  6. 開発正本限定の JavaScript 限定型チェック（`npm ci --ignore-scripts --no-audit --no-fund` 後に `npm run typecheck`）
- **Docker CI（`.github/workflows/docker-poc.yml` / `full`）**:
  手動起動（`workflow_dispatch`）またはリリース公開ワークフローからの呼び出し（`workflow_call`）で、Compose 構文、イメージビルド、PHP 拡張・SQLite 版照合、Linux ping、配備初期化診断、bootstrap 秘密、操作ロック、HTTP・認証付き API、SQLite／セッション永続化、停止型完全バックアップ・復元、`scripts/docker-update.sh`・`scripts/docker-restore.sh`、公開スナップショットからの Docker ビルドと Apache 構文を一括検証します。
  なお、Docker の containerd image store では同一内容の再ビルド後も稼働コンテナが旧イメージを参照する場合があるため、`docker-update.sh` は成功時に自身が生成した退避タグだけを解除します。

### GitHub Actions の固定参照と更新

[`php-syntax-check.yml`](../.github/workflows/php-syntax-check.yml) などでは、第三者 Actions の `uses` を 40 桁の full commit SHA へ固定し、対応するリリース版をコメントへ記録します。

| Action の公式配布元 | 採用版 | 固定 commit SHA |
| --- | --- | --- |
| [actions/checkout](https://github.com/actions/checkout) | [v4.4.0](https://github.com/actions/checkout/releases/tag/v4.4.0) | [`11d5960a326750d5838078e36cf38b85af677262`](https://github.com/actions/checkout/commit/11d5960a326750d5838078e36cf38b85af677262) |
| [shivammathur/setup-php](https://github.com/shivammathur/setup-php) | [2.40.0](https://github.com/shivammathur/setup-php/releases/tag/v2.40.0) | [`eb7c497e18156a6bbabfef1d3a82760b9eda3962`](https://github.com/shivammathur/setup-php/commit/eb7c497e18156a6bbabfef1d3a82760b9eda3962) |

軽量 CI の token 権限は workflow 全体で `contents: read` だけを指定します。更新時は公式リポジトリでリリース内容を確認し、`git ls-remote --tags` で注釈付きタグの `^{}` コミット SHA を照合した上で、`uses` の full SHA・版コメント・上表を同じ Pull Request で更新し、実 GitHub Actions の成功を確認します。SHA 固定の対象は Action 本体であり、runner イメージや外部配布物の不変性まで保証しません。

### JavaScript の限定型チェック

開発正本では、既存 JavaScript（ES Modules）のまま TypeScript 5.9.3（推移的依存なし）による限定的な静的型チェックを行います。本番サーバーへ Node.js や TypeScript を追加せず、`.ts` 変換や bundler は導入しません。

```bash
npm ci --ignore-scripts --no-audit --no-fund
npm run typecheck
```

Windows で npm のシェルスクリプトが動かない場合は `npm.cmd` を使用します。既存の `node --test tests/*.test.mjs` は依存導入なしで実行できます。

- **検査対象**: 本体は `public/js/core/link-route-data.js` と `public/js/canvas/manual-link-route.js`（各ファイルの `// @ts-check` で有効化）、保存境界は `public/js/core/resource-save.js` の公開関数 JSDoc 注釈と型契約テスト（`tests/types/link-route-contract.js`、`tests/types/resource-save-contract.js`）。
- **境界と維持方針**: `resource-save.js` 本体全体・未注釈の呼出元・実行時 JSON 検証は静的型だけでは保証しないため、既存の実行時検証と回帰テストを維持します。`save-queue.js` や `state.js` への全体展開は据え置きます。依存更新時は `package.json` と `package-lock.json` を同時に更新し、`npm audit`・`npm audit signatures`・型チェック・関連回帰を確認します。

### 機能別・領域別の短縮確認と人による受入確認

機能変更時に使う代表的な短縮コマンドと、実ブラウザで人が確認する要点を領域別にまとめます。全テストスイートの一覧は [テストスイート構成ガイド](../tests/README.md) を参照してください。PHP はサーバー側の変更に直接関係するスイート・ケースを選び、全件回帰の要否は[確認の範囲と再実行](#確認の範囲と再実行)に従います。

#### 建物・フロア階層と建物ビュー・2 棟比較

```powershell
# 建物・フロア階層と台帳・配置への影響
node --test tests/building-hierarchy-ui.test.mjs tests/hierarchy-conflict-reload.test.mjs tests/view-combobox.test.mjs tests/main-init.test.mjs tests/view-save-races.test.mjs tests/placement-mode.test.mjs tests/property-drafts.test.mjs tests/ledger-drafts.test.mjs tests/ledger-view-filter.test.mjs tests/device-bulk-edit.test.mjs tests/device-validation.test.mjs tests/dashboard.test.mjs tests/dashboard-ui.test.mjs tests/print-model.test.mjs

# 建物ビュー・位置合わせ・2 棟比較
node --test tests/building-view.test.mjs tests/building-view-ui.test.mjs tests/building-view-save.test.mjs tests/building-view-toolbar.test.mjs tests/view-combobox.test.mjs tests/main-init.test.mjs tests/building-hierarchy-ui.test.mjs tests/hierarchy-conflict-reload.test.mjs
```

- **階層 API・DB を変更した場合**: `BuildingHierarchyTest` で階層の保存・削除・競合、旧階層の移行と診断を確認します。復元契約に影響する場合は Web ZIP の `BackupTest` と完全 ZIP の `tests/full-backup.test.php` から該当する確認を選びます。
- **人による画面確認**: 統合ツリーと階層検索、機器個票・台帳・一括編集の設置フロア選択と同名フロア区別・解除、配置候補の推薦順。建物ビューの平屋・複数階・地下階・図面なし階の初期フィットと透過、狭幅でのタッチ・キーボード・平行移動、ガイドと簡易自動整列・マーカー追従・保存競合時の入力保持、フロア間接続の模式線と `×N` の視認性・明細から個票遷移後のフォーカス復帰、2 棟比較の建物追加・基準フロア選択・建物間接続。

#### 共通接続・ポート・VLAN・手動経路・交差表示

```powershell
# 経路・交差・表示設定
node --test tests/link-route-data.test.mjs tests/manual-link-route.test.mjs tests/link-route-resolver.test.mjs tests/link-router.test.mjs tests/link-crossings.test.mjs tests/link-display-settings.test.mjs

# 経路編集・保存・競合
node --test tests/manual-link-route-edit.test.mjs tests/link-route-editor.test.mjs tests/canvas-context-toolbar.test.mjs tests/property-drafts.test.mjs tests/view-save-races.test.mjs tests/save-queue-resilience.test.mjs tests/auto-save.test.mjs tests/main-init.test.mjs

# 経路・交差計算のマイクロベンチマーク
node scripts/benchmark-link-routing.mjs
```

経路ベンチマークは合成データで経路解決と交差・ラベル計算を分けて測ります。同じ端末・データを使い、他の重い処理を並行させずに比較してください。DOM 生成、ブラウザの描画、ドラッグ追従は測らないため、画面性能の受入を代替しません。

- **接続・ポートの API・DB を変更した場合**: 保存・競合は `ConnectionSaveTest`、未移行 VLAN の DB 移行は `PortVlanMigrationTest`、診断は `DataQualityTest` を参照します。Web ZIP・完全 ZIP の互換性に影響する場合は `BackupTest`・`tests/full-backup.test.php` の該当する確認を選びます。
- **人による画面確認**: 論理・物理ビューの集約線とラック端点の明細表示、接続検索・接続表示切替・一括設定、旧接続の確認・解消と未移行 VLAN 再設定、手動経路のドラッグ・折れ追加／削除・自動復帰、山形ブリッジ／透過切れ目と接続強調の視認性・印刷との一致。

#### ラックビュー・棚板・キャンバスメモ・印刷

```powershell
# ラック・棚板・メモ
node --test tests/rack-layout.test.mjs tests/rack-depth.test.mjs tests/rack-ui.test.mjs tests/rack-transfer.test.mjs tests/rack-shelf-layout.test.mjs tests/rack-shelf-save.test.mjs tests/floor-rack-save.test.mjs tests/canvas-notes.test.mjs tests/canvas-note-data.test.mjs

# 印刷モデル・UI
node --test tests/print-model.test.mjs tests/print-ui.test.mjs tests/main-init.test.mjs tests/modal-stack.test.mjs
```

- **ラックの保存・移設・復元を変更した場合**: `ResourceSaveTest` で保存・移設・競合を、`BackupTest`／`BackupAcceptanceTest` で Web ZIP の往復・変換・復元失敗時の保全を確認します。完全 ZIP や旧スキーマからの移行に影響する場合は `php tests/full-backup.test.php` も対象です。実行範囲は[確認の範囲と再実行](#確認の範囲と再実行)に従います。
- **人による画面確認**: ラック空き U ドラッグ選択・前後面・棚板連続追加・物理配置図のラックアイコン相互移動、メモのドラッグ・色選択・装飾・狭幅折り返し、印刷プレビューの左右／上下配置（850px 境界）および紙・PDF での 1 ページ収まり・文字可読性・通常 UI 除外。

#### ビュー検索・一時通知・複数画面競合

```powershell
node --test tests/view-combobox.test.mjs tests/toast.test.mjs tests/auto-save.test.mjs tests/property-drafts.test.mjs tests/view-save-races.test.mjs tests/placement-mode.test.mjs tests/canvas-context-toolbar.test.mjs tests/management-modal.test.mjs tests/main-init.test.mjs
```

- **人による画面確認（複数画面・複数利用者での受入）**: 別ブラウザまたは別プロファイルの admin セッション 2 画面で、別機器・別ビューの独立保存と同一対象の 409 競合・再読込、新規作成の ID 非重複、機器削除の影響ビュー競合、通信遮断時の未確認状態と再確認（新規作成は再送せず再読込）、CSV 取込・構成復元後の世代失効と再読込、ビュー名交換の正常保存、および通常操作の通知頻度・認証失効バナー・ビュー検索の狭幅動作を確認します。
  - 既存対象の保存で DB busy により 503 が返った場合も、保存待ちの入力と「保存状態を確認」までに行った追加編集・削除が残り、確認後に再試行できることを確認します。新規作成を含む場合は 503 後も再送せず、再読み込みで登録結果を確認します。
  - 画面 A で機器の画像だけを変更し、画面 B で同じ機器の属性を変更・保存します。その後、画面 A で同じ機器の属性を編集・保存すると 409 になり、画面 B の変更を上書きしないことを確認します。

#### SVG アイコン・ブランド資産

`public/assets/icons/` 配下は `brand/`（ブランド 5 種）、`devices/`（PC を含む機器 9 種）、`toolbar/`（左作業パレット 8 種）、`app/`（上部操作 7 種）の 4 区分で管理します。PNG 原案は画面用資産に使いません。

- **機器アイコン 9 種の共通仕様**: `viewBox="0 0 64 64"`、背景透過、外周から 4 単位以上離し外形線幅 3・丸い線端と接合。グラデーション・影・文字要素・外部依存を使わず、固定の状態 LED を描かない（`l2-switch.svg`, `l3-switch.svg`, `router.svg`, `firewall.svg`, `access-point.svg`, `server.svg`, `printer.svg`, `pc.svg`, `other.svg`）。
- **操作用 15 種・ブランド 5 種の共通仕様**: 操作用は `64×64`・透過背景で配色済み（`currentColor` 単色化なし）、外部 SVG を `<img>` で参照し装飾画像は `alt=""`・`aria-hidden="true"` とする。正式ロゴ（`brand/netarium-logo.svg`、`254×64`）と Compact マーク（`brand/netarium-mark-compact.svg`、`64×64`、favicon 共用）を使い分け、ヘッダー 1150px 以下では `<picture>` で Compact へ切り替える。
- **人による画面確認**: XML 妥当性・外部依存なし・状態クラス非干渉を確認した上で、実画面の通常幅・狭幅、白／淡色／暗色背景、hover・active・disabled、Ping 状態枠との判別性、ロゴ可読性と favicon を確認します。

#### 配備 PowerShell スクリプトの文字コード規約

公開成果物に含まれる配備・運用用 PowerShell スクリプト（`scripts/*.ps1`）は、日本語 Windows Server の Windows PowerShell 5.1（CP932）での文字コード誤認と改行破損を防ぐため、**BOM なしの純粋な ASCII（`0x00`〜`0x7F`）のみ**で記述します。公開スナップショット生成および軽量 CI で fail-closed 検査します。テスト用スクリプト（`tests/*.ps1`）はテストデータの非 ASCII リテラルを許容しますが、コメントは ASCII 英語で記述します。

## 自動テスト（回帰確認テスト）

主要 API の振る舞い・スキーマ・状態変化・競合検知を固定する自動回帰テスト基盤を整備しています。全件実行と再実行の要否は「[確認の範囲と再実行](#確認の範囲と再実行)」に従って判断してください。

### 特徴

- **完全隔離**: テスト実行時に専用の一時 SQLite DB および一時ディレクトリ（システム一時ディレクトリ配下）を自動作成し、テスト終了時に自動削除します。本番 DB（`data/db/data.sqlite`）や運用ディレクトリに副作用を与えません。
- **公開ルート分離**: `tests/TestServer.php` はプロジェクトルートを受け取り、ビルトインサーバーの DocumentRoot を `public/` へ設定します。
- **外部依存なし**: Composer や PHPUnit などの外部パッケージを必要とせず、PHP 標準機能（ビルトイン Web サーバー、cURL、PDO SQLite）と Node.js 標準の `node:test` で動作します。

### 実行方法

#### PowerShell（推奨）

```powershell
powershell -ExecutionPolicy Bypass -File scripts/run-tests.ps1
```

#### PHP CLI からの直接実行

```powershell
php tests/regression_test.php
```

#### 完全バックアップ・JavaScript 単体テスト

```powershell
# 完全バックアップ（PHP ヘルパー・Docker ランナー）
php tests/full-backup.test.php
php tests/docker-backup-runners.test.php

# JavaScript テスト（通常は対象ファイル指定、必要時に全件）
node --test tests/<target>.test.mjs
node --test tests/*.test.mjs
```

### テスト対象スイート

PHP 回帰（`tests/suites/*.php`、27 スイート）、完全バックアップ／Docker ランナーテスト、PowerShell 配備モックテスト、JavaScript テスト（`tests/*.test.mjs`）、および公開タグ実資材によるバックアップ互換性 smoke の全一覧と権限要件は [テストスイート構成ガイド](../tests/README.md) を正本として参照してください。

## 想定規模・性能基準・評価手順

### 1. 想定規模プロファイル

以下は全構成の一括ロードとリソース単位保存を検証する運用プロファイルです。登録上限は `src/Core/Config.php` のビュー 100 件、1 ビューの配置 2,000 件、共通接続の全体 50,000 件です。画像の件数・総量はクォータ設定時のみ制限します。プロファイルの件数は検証用であり、配備先で同じ性能を保証するものではありません。

- **推奨プロファイル（日常運用の目安）**:
  - 機器: 500 台
  - ビュー: 10 件（うち floor ビュー 5 件、topology ビュー 5 件）
  - 総配置: 1,000 件（1 ビューあたり最大 100 件、機器はビュー間で再使用）
  - 共通接続: 2,000 件（100 台ずつを配置した各ビューの機器ペアを元に生成）
  - 図面画像: 5 枚（計 20 MiB）
  - 同時利用条件: 閲覧 3 者・編集 1 者
- **上限近傍プロファイル（配備・リソース限界の確認）**:
  - 機器: 5,000 台
  - ビュー: 100 件（うち floor ビュー 40 件、topology ビュー 60 件）
  - 配置と共通接続: 1 ビューの配置 2,000 件に対して接続 5,000 件、他 99 ビューの配置 10 件ずつに対して接続 20 件ずつを生成（総配置 2,990 件、共通接続 6,980 件）
  - 図面画像: 40 枚（計 80 MiB）
  - 同時利用条件: 閲覧 5 者・編集 2 者
- **画像容量境界プロファイル（ストレージ・ZIP 限界の検証）**:
  - ビュー: 100 件（すべて floor ビュー）
  - 図面画像: 100 枚（各 2 MiB〜10 MiB）
  - 写真画像: 機器あたり最大 3 枚（400 台×3 枚＝1,200 枚、各 1 MiB〜10 MiB）
  - 画像保存の全体一律上限は設けず、Web ZIP は画像実体を含めないため ZIP 24 MiB・展開後 64 MiB・JSON 2 ファイルの境界を独立に検証します。

### 2. 評価指標と暫定目標値

同一端末・同一データを用いて「ウォームアップ 1 回＋5 回本測定」を行い、中央値、最大値、成功率、HTTP 応答サイズ、PHP 各要求のピークメモリ、ブラウザ JS heap、Long Task を記録します。

| 対象操作 | 暫定目標値（推奨規模） | 備考 |
|---|---|---|
| API `load` | 3.0 秒以内 | 初期表示・ビュー切替データ取得 |
| API `save_resources` / 全体操作 `save` | 5.0 秒以内 | 変更リソース／全体構成の保存と世代更新。既存の計測スクリプトは全体 `save` を測定 |
| クイック検索 | 入力完了から描画完了まで 300ms 以内 | ツールバー検索インクリメンタル反映 |
| 台帳モーダル検索 | 入力完了から描画完了まで 300ms 以内 | 機器台帳一覧フィルタリング |
| ドラッグ中描画 | pointermove→次フレーム描画 p95 50ms 以内 | 機器配置移動時の追従性 |
| 1 ビュー全リンク経路再計算 | 200ms 以内 | 100 配置・200 リンク時の自動経路計算 |
| データ品質診断 (`data_quality`) | 5.0 秒以内 | 参照整合・未配置・類似名診断 |
| バックアップ出力 (`export_backup_zip`) | 60.0 秒以内 | 実データと ZIP 作成、作業領域空き容量確認 |
| 復元プレビュー (`preview_backup_restore`) | 60.0 秒以内 | ZIP 展開・JSON パース・検証 |
| 復元確定 (`commit_backup_restore`) | 120.0 秒以内 | 自動バックアップ退避・DB 置換・画像反映 |
| PHP 要求ピークメモリ | 1 要求 256 MiB 以下 | バックアップ出力・復元含む |
| ブラウザ JS heap | 通常表示 256 MiB 以下 | Canvas および内部キャッシュ含む |

#### 並行利用条件

- **推奨規模**: 閲覧 3 者＋編集 1 者の同時アクセスにおいて、API `load` が 10 秒以内かつ 5xx エラーなしで応答すること。編集 2 者が同一機器または同一ビューの同じ `resource_revision` から `save_resources` を実行した場合は、一方が 200、他方が 409 となること。別機器・別ビューは両方 200 で保存できること。全体操作 `save` は従来どおり全体世代の競合を検出する。復元実行中は 409 排他エラーで通常処理が安全に拒否されること。
- **上限近傍**: 閲覧 5 者＋編集 2 者で同様の指標を記録する。PHP メモリ 512 MiB／1 要求 120 秒以内という暫定配備境界と、正しい成功または明示的な 400/409 を確認する。ただし推奨規模の応答時間を上限近傍での保証と取り違えてはならない。

#### 目標未達時の判定ルール

測定結果が目標値に未達であった場合、後から目標値を都合よく緩和・書き換えることは禁止します。未達の事実はそのまま課題として明記します。推奨規模を下方修正する場合は、半分のプロファイル（機器 250 台、ビュー 5 件、総配置 500 件、総リンク 1,000 件、図面 10 MiB）を同手順で測定した結果に基づいてのみ判断します。

### 4. 実行方法

以下のコマンドで合成データによる API 計測と境界確認を実行します。ブラウザ操作の計測は、`--prepare` で作成した隔離環境で別途行います。保存先には、運用データのない新規または空のディレクトリを指定してください。
画面・経路・画像処理などのリリース対象変更後は、影響するプロファイルを同じ基準で評価します。PHP 組込みサーバーでの測定と、配備先 IIS FastCGI のメモリ・タイムアウトを含む測定は区別してください。

```powershell
# 推奨プロファイルの測定（ウォームアップ1回＋5回本測定）
php scripts/benchmark-performance.php --profile recommended --iterations 5

# 上限近傍プロファイルの測定
php scripts/benchmark-performance.php --profile near-limit --iterations 5

# 画像容量境界プロファイルの測定
php scripts/benchmark-performance.php --profile image-boundary --iterations 1

# ブラウザ検証用一時領域の構築
php scripts/benchmark-performance.php --prepare "C:\temp\netarium_bench" --profile recommended
```

## 配備スクリプトの確認

IIS の配備・更新・ロールバックの処理や設定を変更した場合は、統合確認として次の順で確認します。
通常の画面・機能変更のたびにこの全手順を実行するものではありません。

1. 全 PHP の `php -l` と全 PowerShell スクリプトの構文解析を実行する。
2. `scripts/run-tests.ps1` を実行する。
3. 隔離した一時領域で `scripts/check-install.php` を実行する。
4. 検証 IIS で `scripts/setup-iis.ps1` の fresh setup、再実行、`scripts/update.ps1` の更新と失敗時ロールバックに加え、`scripts/uninstall-iis.ps1` の専用・共用環境での保持・完全削除・再実行を確認する。
5. `scripts/verify-security.ps1` でログイン、API、初期設定、非公開パスを確認する。

検証 IIS を用意できない場合は、実施できなかった範囲と理由を Pull Request へ記載します。

IIS を利用できない開発端末では、次のテストで `config/app.php` の生成、HTTP/HTTPS/既存 Binding と SNI・証明書、確認 URL の導出・上書き、IIS サイト設定前の `public/web.config` 配置、サイト・アプリケーションプールと FastCGI の復元、および隔離した模擬 IIS 環境でのアンインストールを確認できます。IIS 操作はテスト内で模擬するため、検証 IIS での fresh setup・更新・アンインストールの確認の代わりにはなりません。管理者権限が必要なテストを含む全一覧は [テストスイート構成ガイド](../tests/README.md) を参照してください。

```powershell
powershell -ExecutionPolicy Bypass -File tests/setup-iis.test.ps1
powershell -ExecutionPolicy Bypass -File tests/deployment-rollback.test.ps1
powershell -ExecutionPolicy Bypass -File tests/fresh-setup-order.test.ps1
powershell -ExecutionPolicy Bypass -File tests/uninstall-iis.test.ps1
powershell -ExecutionPolicy Bypass -File tests/iis-lifecycle.test.ps1
```

検証 IIS での自動スナップショット・シナリオ実行・JSON 報告と手動判定は [開発ガイド（配備の確認）](development.md#配備スクリプトの確認) を参照してください。非 IIS テストは実機での受入判定の代わりにはなりません。
