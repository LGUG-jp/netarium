# Netarium配備試験ガイド

配備・更新・ロールバック・撤去と全損復旧を、業務環境から隔離して確認するための手順です。**本書の破壊的シナリオを新規導入や業務サイトに使用しないでください。** 新規導入は[配備ガイド](deployment.md)、更新は[更新ガイド](update.md)、復旧・撤去は[運用ガイド](operations.md)に従います。

## 試験環境と実施範囲

IIS・PHPの前提条件は[配備ガイド](deployment.md#前提条件)を参照してください。Windows 11の検証環境では、更新試験前に`Get-WindowsOptionalFeature -Online -FeatureName IIS-RequestMonitor`が`Enabled`であることを確認します。無効の場合、`Get-WebRequest`による要求排出確認が失敗するため、管理者が機能有効化を承認・実施してから更新試験を開始してください。配備スクリプトはWindows機能を自動で有効化しません。

## 実IISと人手で確認する範囲

fresh setup、同じ引数の再実行、要求排出タイムアウト、更新成功、更新中のDB移行失敗、完全ロールバック、セキュリティ確認は、実際の検証IISで実施します。WebAdministrationが未導入、管理者権限がない、または検証用サイトを用意できない環境では、そのIIS範囲を未実施として記録します。PHP構文、PowerShell構文、回帰テスト、隔離CLI確認も、実際に実行した範囲だけを記録し、実IISの確認とは分けます。

## ログイン並行照合とSQLite競合の受入（#204／#72）

[#204](https://github.com/LGUG-jp/netarium/issues/204)の実IIS条件は未受入です。専用Site・Poolと同一の合成DBを用意し、配備SHA、OS／IIS／PHP／SQLiteの版、PHP build・SAPI・実行主体、FastCGIの`maxInstances`・timeout、稼働PID／起動時刻、OPcache反映方法を#72へ記録します。直接`php-cgi -b`の試験はFastCGIプロトコルとPHP処理の証拠であり、IISのworker構成・ルーティング・timeoutの代替にはしません。

1. **残り1枠**：同一合成利用者の失敗を4回にし、別Cookie・CSRFの2要求を異なるworkerへ送ります。誤値／誤値、誤値先行／正値後続、正値先行／誤値後続を少数回ずつ実施します。取得済みの枠・実照合開始／結果・応答・監査終端・カウンターを対応づけ、後続の候補が照合前に拒否されることを確認します。フォームの制限・不一致はHTTP 200、監査はそれぞれ429／401です。成功は302、監査200、カウンター解除です。正値先行が成功する前の後続正値も制限対象となります。
2. **SQLite競合**：配備先のjournal modeで実施し、検証用コピーではDELETE／WALも分けます。予約前のwriter競合は503・未消費、予約後の保存競合は503・取得済み枠保持を確認します。非busy内部障害の一般化500とは分け、SQLiteのエラーコードと発生段階をサーバー側で照合します。正値の内部照合成功だけでログイン成功と判定せず、セッション成立と次の保護要求まで確認します。
3. **全DBロックの回避**：一方の実照合を一時停止し、別利用者のログイン、認証済み読取、別接続の小規模な業務書込みが継続できることを確認します。照合中にDB writer lockや未完了SELECTが残る場合はFAILとします。要求数、処理時間、busy待ち、worker数を記録し、負荷条件と認証制限の成立を区別します。
4. **中断と解除**：予約後のworker停止では取得済み枠が残り、中断で再利用できないことを確認します。障害解除後の同じ匿名Cookie・CSRFによる再試行、成功時解除、実時間300秒後の回復、管理者再設定・復旧CLIの既存解除を確認します。CSRF不正・不適合ユーザー名は未消費です。強制停止と通常例外は別シナリオとして記録します。
5. **資格情報の世代競合（#222）**：旧パスワードの照合中に実APIで管理者再設定を確定し、別workerへ5回の誤ログインを送って新しいロックを形成します。6回目の照合前拒否を確認後、旧要求を再開し、成功セッションを作成せず、ロック行（回数・期限）と`last_login_at`が不変であること、監査が認証失敗であること、7回目も照合前拒否されることを確認します。秘密を記録しない専用合成利用者で実施し、直列要求の成功を並行競合の合格に流用しません。

観測にはアクセス制限した一時診断または要求ID付きのサーバー側ログを使い、パスワード・ハッシュ・Cookie・CSRF・実在利用者を出力しません。診断を撤去し、各項目のPASS／FAIL／SKIPと理由を#72へ記録します。成立／不成立／環境依存の範囲を#132のP-01と#109へ引き継ぎ、ローカル成功だけで脆弱性成立・解消やリリース承認を断定しません。

## HTTP互換CSP・HSTS・Cookieの受入（#202／#72）

[#202](https://github.com/LGUG-jp/netarium/issues/202)は正式版前の実装・受入対象です。隔離IISの通常のHTTPホスト名（localhost特例に依存しない）と、有効証明書を持つHTTPSホストを別々に準備します。[HTTP許容条件とセキュリティ設定](deployment.md#http運用の許容条件と記録202)に従い、対象commit、OS／IIS／FastCGI／PHP／ブラウザ版、worker数、実施者、PASS／FAIL／SKIP／N/Aと理由を#72へ記録します。合成HTTPS変数のPHP試験は実TLS・Cookie prefix・HSTS記憶の受入ではありません。

1. **証明書なしのHTTP配備**：`-Protocol http`でfresh setup、秘密発行、初期登録、ログイン、利用者管理、機器・ビュー・メモ編集、自動保存、図面と機器画像の登録／表示、CSV出力／取込、構成情報ZIP出力／preview／復元／セッション保持と再読み込み、ガイドを操作する。HTTP一律拒否・自動HTTPSリダイレクトがなく、保存後の再読込とDB／照合済み画像参照が一致することを確認する。HTTPSでも同じ一連の操作を行う。
2. **Report-Only分析と強制CSP**：PHPの`csp_report_only=true`と静的IISのReport-Only設定で上記操作・各モーダル・印刷縦横／図面／メモ／PDF・ガイドの拡大と閉鎖を確認し、違反と原因を記録する。必要な修正後に強制へ切り替えて同じ操作を行う。nonceがレスポンスごとに変わり、HTML内APP_CONFIG・印刷styleと一致すること、匿名ページ・302・API拒否・画像・静的help・IISエラーでもCSPが適用されることを確認する。上位設定を含む実効CSPの重複・矛盾・適用漏れを検査する。
3. **CSPの拒否境界**：隔離画面でnonceのないinline script、inlineイベント、eval、style属性、外部script、objectが拒否されることを確認する。正規module、style.propertyによるパン・ズーム／移動／色／図面位置と透明度、印刷用nonce style、同一originのAPI、blob／data画像は動作することを確認する。画面への機密値注入や業務データの変更は使わない。
4. **Cookieと切替**：HTTPSの`__Host-netarium_session`がSecure／HttpOnly／SameSite=Strict／Path=/／Domainなし、HTTPの`netarium_session`がSecureなし／他属性同じで実ブラウザに保存され、ログイン・logout・再ログインできることを確認する。更新前legacy Cookie、新旧共存、別タブ、HTTP→HTTPS→HTTP、IDを別名Cookieへコピーする不正再利用を独立セッションで試す。切替時の再ログイン、旧Cookie失効、現行HTTPS認証の保持、logoutとidle／absolute期限切れ後の拒否を記録する。Cookie・CSRF値を証跡へ掲載しない。
5. **TLS終端とworker反映**：直接IIS TLS、非標準HTTPSポート、承認済みTLS終端の各構成で実際のHTTPS判定とCookie／HSTSを確認する。未信頼端末のX-Forwarded-Proto／Forwarded偽装、プロキシ側の上書き、バックエンドの直接到達禁止を試す。プロキシからバックエンドへの接続がHTTP／HTTPSのどちらでも外部方式を判定できること、複数値や欠落の転送値をHTTPSと誤認しないことを確認する。全対象workerの設定・応答を確認し、CLIだけで反映済みとしない。
6. **HSTS opt-inと切戻し**：初期nullではHTTPSでもHSTSなし、明示300秒ではHTTPSだけに`max-age=300`、HTTPではなし、includeSubDomains／preloadなしを確認する。静的も管理するSite／プロキシ発行の場合はPHPをnullとし、発行元を一つにする。上位IIS／プロキシの追加ヘッダーも検査する。専用の同一ホストで導入前のHTTPアクセスと、HTTPSで記憶後のHTTPアクセスの違い、`max-age=0`受信後の復帰を確認する。未接続端末・証明書期限切れ・アプリ無効化だけでは即時復帰しない制約を記録し、HTTP併用ホストでは有効化しない。

HTTP・HTTPSの結果は別記録とし、生HAR、Cookie、CSRF、パスワード、初期登録用秘密、実画像は共有しません。#132のL-01（Low）再評価ではHTTP通信の盗聴・改ざん、上位設定、ブラウザに残るHSTS、未反映workerの限界を残し、#109で正式公開可否を判断します。文書・ローカル試験だけで#72の受入PASSとしません。


## セキュリティヘッダーの責任分担の受入（#249）

隔離 IIS で、PHP と IIS の [責任分担](deployment.md#csphstsセッションcookieの設定202) を実効レスポンスから確認します。
HTTP と HTTPS を別々のセッションで確認し、対象 SHA、IIS／PHP の版、上位設定、確認した経路と結果を PR に記録します。
同名ヘッダーを上書きして表示するクライアントでは重複を検出できないため、生のヘッダー行を大文字小文字を区別せず数え、カンマ結合された重複値も不合格とします。
Cookie、CSRF、合成利用者のパスワードは記録しません。

| 応答 | 対象の 3 ヘッダー | CSP と認証・キャッシュの確認 |
| --- | --- | --- |
| 認証済み機器画像の原寸・サムネイル、図面 | `nosniff`／`SAMEORIGIN`／`same-origin` が各 1 回 | PHP の nonce 付き CSP が 1 回、画像内容と寸法が正しく、`Cache-Control: private, no-store` |
| 未認証・失効後の画像 URL | 同上 | ログインへの 302、画像本文なし、`private, no-store` を維持 |
| 通常 PHP・API | 同上 | HTML の nonce と CSP が一致。未認証 API は 401、通常ページはログインへ 302 |
| 静的 SVG・CSS・HTML | 同上 | IIS の nonce 不要 CSP が 1 回。PHP の CSP と混在しない |
| IIS が PHP 起動前に拒否する要求 | 同上 | `image_upload.php` へ 31 MiB 超を送って拒否されること、PHP 未到達とヘッダー保持を確認。対象 IIS のステータス／サブステータスと、404.13 の場合は既存カスタムエラー本文を記録 |

二重エスケープした URL など、容量超過以外の要求フィルター拒否でも同じ 3 ヘッダーを確認します。
共通ヘッダーを PHP 入口から除外すると、これらの拒否応答に PHP が補完できないため、継承を維持します。
IIS の版・設定による 413 等の応答を 404.13 のカスタム本文確認済みとは扱いません。

PHP の Report-Only 切替では強制 CSP が残らず、Report-Only が 1 回だけであることも確認します。
HSTS は初期 null で HTTP／HTTPS ともなし、明示 300 秒では HTTPS のみ、0 では HTTPS に `max-age=0` を送ることを確認します。
Site HSTS やプロキシを利用する場合は、その発行元との重複も調べます。
新しい PHP 入口や上位設定を導入した場合は再確認し、この限定受入を #72 の全件受入や #109 のリリース承認に流用しません。

## 重点調査後の横断受入（#181／#72）

以下は#181のコード分析・隔離試験では判定していない実機項目です。合格の記録ではありません。専用の架空データで、対象commit、OS／IIS／PHP／ブラウザ、要求数、操作順、応答、再読込後のDB参照と画像ファイルの整合を#72へ記録してください。

- 実ブラウザ2セッションで、保存中のビュー切替と後続編集、別セッションの削除、409後の再読込・再試行、ZIP復元前から開いている画面の保存を確認する。別ビューの確定値・未適用入力を失わず、削除や復元を古い内容で上書きしないことを判定する。
- 機器・ビューの削除／再登録後に、複数ビューの配置・接続・画像・台帳・一括編集対象・印刷を再確認する。CSVの日本語・引用符・改行・空欄は実際に使用する表計算ソフトでも往復し、未選択の構成が変わらないことを確認する。
- 図面上限付近で通常成功とFastCGI timeout・worker停止・容量不足・NTFS ACLによる削除失敗を分ける。障害注入は検証専用Siteで事前に承認し、旧画像・DB世代の保全、中間ファイルと孤立参照の有無、後始末の可否を確認する。PHPが例外を処理できる失敗とプロセス強制終了を同じ結果として扱わない。
- 500／501接続、2,000配置／5,000接続の疎・密配置で、手動幹線、機器移動、hover／選択、パン・ズーム・印刷、端点の識別と応答時間を確認する。#179の探索上限後に残る衝突はNode計算の成功では解消しない。
- 同時保存・画像変換・認証時のFastCGI worker数、処理時間、ピークメモリ、DB busyからの復帰を記録する。認証・画像の既存受入と重複する部分は同じ証跡を参照し、#132の全体監査完了とは扱わない。
- [#185](https://github.com/LGUG-jp/netarium/issues/185)の認証設定切替は、下記の[専用受入手順](#認証設定切替とopcacheの受入18572)でOPcacheの共有範囲・安全な適用方法と全HTTP workerへの反映を判定する。

再現済みの内部ビュー名衝突[#184](https://github.com/LGUG-jp/netarium/issues/184)は別修正後に再試験します。#181の調査完了だけで既知不具合を解消済みとせず、タグ固定前の扱いは#109で判断します。

## 認証付き画像のキャッシュ切替の受入（#200／#72）

以下は[#200](https://github.com/LGUG-jp/netarium/issues/200)の実IIS・実ブラウザでの未受入項目です。隔離IISと架空利用者・画像を使い、[運用ガイドのキャッシュ方針](operations.md#認証付き画像のキャッシュ方針と更新後の再読込200)に従って確認します。隔離HTTPやURLキーのモデル判定は、実ブラウザのキャッシュ動作を確認した証拠ではありません。

1. **旧キャッシュを保持した更新**：DevToolsの「Disable cache」をOFFにし、通常再読込で旧版の機器画像原寸、`size=thumb`、フロア図面の3種をHTTPキャッシュへ保存します。旧URL、`private, max-age=86400`の応答とキャッシュからの再利用を記録し、同じ画像・ID・`v`のまま更新します。キャッシュ消去や強制再読込で切替条件を変えず、未保存編集を既存の保存手順で保全してから画面を通常再読込します。全URL生成箇所の画像参照に既存の`v`と`cache_policy=200-1`があり、新URLがメモリ／ディスクキャッシュの再利用ではなくnetwork要求となり、`Cache-Control: private, no-store`で応答することを確認します。
2. **再要求と認証失効**：戻る操作、別タブ、ログアウト、利用者停止、idle timeout、absolute timeoutをそれぞれ独立したセッションで試します。3種の新旧URLを再要求し、サーバーへ到達した要求ごとの認証結果、HTTPステータス、画像本文の有無を記録します。既表示DOMや戻る操作で残った画像と、新たなHTTP応答を区別し、既表示の画像が残ることだけで認証成功と判定しません。旧URLがfresh cacheから再利用されてサーバーへ到達しない場合も記録し、旧キャッシュを消去済みとは扱いません。
3. **成功・拒否・障害応答**：未ログインでの要求と、400／404／405／409／500／503等の該当するエラー経路を検証専用環境で確認します。既存の認証・リダイレクト・エラー処理を維持し、画像本文を不正に返さず、成功・拒否・障害応答の`private, no-store`がPHPセッションや認証busyの503で上書きされないことを確認します。成功時の画像MIMEと`X-Content-Type-Options: nosniff`、各エラーでの既存MIME・nosniffの扱いも記録します。ETag／304を追加していないこと、サーバー側のサムネイル保存、業務データ、localStorage、入力、自動保存が変更されないことを確認します。
4. **FastCGI反映と再転送コスト**：全配備ノード・対象FastCGI workerへの更新反映を、要求とworkerのPID／起動時刻を対応づけて確認します。OPcacheや共有構成の反映方法は[認証設定切替の受入](#認証設定切替とopcacheの受入18572)の確認範囲に合わせ、CLI成功や単一workerの応答だけで全worker反映としません。旧版と更新後で同じ画像・表示条件・通常再読込回数を使い、3種の再転送量と応答時間を測定し、通信量増加を含め配備先の受入基準で判断します。

対象commit（更新前後）、実施者・日時、OS／IIS／PHP／ブラウザ版、キャッシュ設定、worker反映方法、操作順、生成URL、network到達・キャッシュ再利用の別、HTTPステータス・ヘッダー・転送量・応答時間、PASS／FAIL／SKIP／N/Aと理由を[#72](https://github.com/LGUG-jp/netarium/issues/72)へ記録します。Cookie、セッションID、CSRF値、パスワード、実画像や機密情報を含む生ログ・HARは掲載しません。旧画面・旧URLや保存済み画像・スクリーンショットの回収を保証する試験ではありません。

#72の受入PASSは未実施です。文書整備や隔離試験の成功で実機受入を完了扱いにせず、[#132](https://github.com/LGUG-jp/netarium/issues/132)のM-07総合監査と[#109](https://github.com/LGUG-jp/netarium/issues/109)の正式リリース判断は別に残します。

## スナップショット・実行時機密領域の保護の受入（#198／#72）

以下は実ACL・IISでの未受入項目です。管理者権限を使える隔離Windows環境で、合成のPool資格情報・DB・設定・セッションだけを用い、対象commit、OS／IIS／PHP版、操作順、ACLと実読取り結果を#72へ記録します。実秘密、合成秘密の値、Cookie、暗号文の内容は証跡に含めません。権限不足で実施できない項目は未実施のまま残し、コード変更やローカル回帰を受入PASSに置き換えません。

1. 親ディレクトリに`BUILTIN\Users`のRead継承を付けてfresh setup・再実行・更新を行う。秘密の書込み前からスナップショットのルートと配下がSYSTEM・Administrators専用であり、DB・設定・`iis-secrets.bin`を別ローカル利用者と別Poolが実際に開けないことを確認する。ACL一覧だけで実読取り拒否を判定しない。
2. 合成のパスワードを使ったPoolで、`manifest.json`が`Version=2`、`Iis.AppPool.Password=null`であり、秘密が`iis-secrets.bin`に分離されていることを確認する。同一ホストの別管理者による復元と、復元したPoolの起動を確認する。LocalMachine暗号化単独では利用者を制限しないことを前提に、ACLによる拒否と復号結果を分けて記録する。
3. `data/`・`config/`の既存の明示Read、広範な継承Read、別PoolのACEを用意し、更新・ACL再適用・rollback後に不要なAllow ACEが残らず、別利用者・別Poolの実読取りが拒否されることを確認する。対象PoolにはDBディレクトリのModifyと設定のReadがあり、`bootstrap`とsnapshotにはReadがないこと、プログラム領域のReadを一律に消していないことも確認する。旧形式の平文秘密を含むsnapshotは削除せず管理ACLで保護し、復旧できることを確認する。
4. 実FastCGIで、有効な`storage_dir`配下の`sessions`へfilesセッションが作成され、別利用者・別Poolが実読取りできないことを確認する。snapshotにセッションが含まれず復元されないこと、旧PHP保存先のファイルを一括削除しないこと、更新後に再ログインできることを確認する。旧保存先の運用失効は対象アプリと共有有無を特定してから行う。
5. 管理専用ACLを設定できない保存先、欠損・破損した暗号文、別ホストへ移したsnapshotで復元を試す。機密保護・復号の事前検査で拒否され、復元対象のファイル・DB・IISが変更されないことを確認する。ホスト移行時はsnapshotのrollbackではなく、既存のZIP復元と承認済み構成記録による再構築・IIS資格情報再設定を確認する。
6. **#220／G0の既存setup再実行**：Site／Poolの開始時の稼働・停止・遷移中（Starting/Stopping）の組合せを記録する。事前検査後にSite停止→要求排出→Pool停止（遷移完了までポーリング待機）が完了してから機密ACLを変更し、正常完了時だけ元の稼働状態へ戻ることを確認する。検証専用資材で子項目のACL書込み失敗・所有者不一致・要求排出timeout・再開失敗（Starting残存を含む）を注入し、Site／Poolが停止したままで自動再開されないこと、DB／設定本文が変わらないことを確認する。停止操作そのものが拒否またはタイムアウトした場合は停止未完了として記録し、PASSにしない。失敗後の再実行が成功しても停止状態を保持し、全対象の保護確認と管理者判断なしに受付を再開しない。

## 初期管理者の所有者確認と一回登録の受入（#193／#72）

これは実IISでの未受入項目です。合成の空DB、専用Site・Pool、通常のHTTPSと接続元制限を使い、対象commit、PHP／IIS版、FastCGI worker数、要求とDBの結果を#72へ記録します。秘密そのもの、パスワード、Cookie、CSRF値は証跡へ含めません。

1. Site起動前に秘密が生成され、`data/bootstrap`がSYSTEM・Administratorsのみ読書き可能で、ApplicationPoolIdentity・一般利用者が読めないことを確認する。管理者が保護ファイルをローカルで読み取り、記録・URL・transcriptに残さず渡せることを確認する。
2. 初期登録前の一般利用予定端末から、秘密なし・不正秘密で登録を試し、HTTP 403かつadmin 0件、digest不変を確認する。接続元制限で端末自体を拒否する環境では、その拒否とアプリの秘密照合を分けて記録する。CSRFだけを取得して登録できないことを判定する。
3. 独立したCookie・ユーザー名を持つ同時POSTを、同じDBを使う実FastCGIの複数workerへ送る。有効秘密で成功は1件のみ、usersのadminは1件、digestなし、完了状態1、後続setupはログインへの302であることを確認する。worker到達の証拠も記録し、単一workerの逐次処理だけで合格にしない。
4. 検証専用環境で監査開始・終端、INSERT、DB busyを失敗させ、admin 0件・秘密未消費を確認する。障害解除後に同じ有効秘密で登録できることを確認する。プロセス強制終了・COMMIT直前の障害は通常例外と分け、DBと監査を[ADR 0009](decisions/0009-initial-admin-bootstrap.md#記録復旧の境界)に従って照合する。
5. 未登録状態で再発行し、旧秘密を拒否、新秘密を許可する。配備再実行・更新で勝手に再発行されず、専用ACLとファイルが保全されること、成功後の平文コピー撤去、登録後の再発行拒否とsetup閉鎖を確認する。
6. 全損復旧では新DB・新秘密で一時adminを登録する。全SQLite復元・rollbackでは入口を停止・要求排出してから初期登録状態を照合し、未完了なら再発行する。旧版へのrollbackで保護を失う場合は一般利用者へ公開しない。
7. 人による実ブラウザで秘密欄のマスク、再表示されないこと、エラー後の再入力、CSRF・パスワード条件、登録後のログインと管理操作を確認する。画面確認はHTTP回帰では代替しない。
8. 初期登録済みの検証DBで、別接続の書込みロック中にログイン済みの読取API・通常ページが利用でき、保存の待ち超過が503となることを確認する。認証照会自体を妨げる排他ロックではAPI・通常ページ・ログイン入口・画像配信が503となり、ロック解除後に元のCookie・CSRFで読取・保存できることを確認する。ロック中に利用者停止・パスワード世代変更を確定した場合は、解除後の次要求で401／ログインへの誘導となることも判定する。秘密・Cookie・CSRF値は記録しない。

#72の実機結果とローカル回帰の範囲を分け、#132のH-01/H-02再評価と#109のタグ・リリース判断へ渡します。#193のコード変更だけで#72・#132・#109を完了扱いにしません。


## 検証IISでの配備ライフサイクル試験

`scripts/test-iis-lifecycle.ps1`は[Issue #73](https://github.com/LGUG-jp/netarium/issues/73)のうち、IIS・ACL・ファイル・DB・HTTPで判定できる状態を記録する受入ハーネスです。業務サイトには使用しません。以下は**隔離した検証Windows Serverの管理者PowerShell**で、リリースルート（`scripts/`があるディレクトリ）から実行する例です。[配備の前提条件](deployment.md#前提条件)に従いIISの`WebAdministration`、PHP CGI、SQLiteを準備し、`localhost:80`のBindingが他サイトと競合せず、このサーバーの検証サイトへ到達することを先に確認します。`C:\staging\netarium`には検証用リリースを配置してサーバー外へ退避してください。Site・Pool名は専用の`Netarium-Lifecycle-`で始まる名前にし、`InstallRoot`、`RollbackRoot`、`SourcePath`、報告先は互いに重複・包含しないパスを使います。実行前にコードとパスを検証環境の値に置き換えてください。

### 共通引数と判定結果

```powershell
Set-Location C:\staging\netarium
New-Item -ItemType Directory -Path C:\LifecycleReports -Force | Out-Null
$base = @{
  SiteName = 'Netarium-Lifecycle-74'
  ApplicationPoolName = 'Netarium-Lifecycle-74'
  InstallRoot = 'C:\LifecycleTest\app'
  RollbackRoot = 'C:\LifecycleTest\rollback'
  SourcePath = 'C:\staging\netarium'
  PhpCgiPath = 'C:\php\php-cgi.exe'
  VerificationUrl = 'http://localhost/'
  Protocol = 'http'
  Port = 80
  HostName = 'localhost'
}
$confirm = 'Netarium-Lifecycle-74/Netarium-Lifecycle-74/localhost'
```

`-VerificationUrl`は**ルートURL**で、スクリプトが確認する`login.php`のパスは付けません。`-HostName`、`-Protocol`、`-Port`をURLに合わせます。HTTPSの場合は証明書と検証用Bindingを先に用意し、URLを`https://.../`、`Protocol`を`https`、`Port`を`443`に変更します。`Fresh`・`Repeat`・`SetupRollback`では`-CertificateThumbprint`も指定します。`-ConfirmTarget`は常に`SiteName/ApplicationPoolName/HostName`を正確に連結した文字列です。

各コマンドの実行後、コンソール末尾の`Lifecycle: ... PASS, ... FAIL, ... SKIP`と終了コードを確認します。`FAIL`または終了コードが0以外なら次の破壊的シナリオに進まず、JSONの`Rows`と状態証跡を調査してください。期待どおりに失敗させる`SetupRollback`・`UpdateRollback`でも、**ハーネス自体の終了コードは0**が合格です。`-ReportPath`は毎回新しいファイル名にします。同じディレクトリに`<名前>.before.json`と`<名前>.after.json`が保存されます。報告先ディレクトリは実行前に作成します。JSONにはパス、IIS構成、ACL、ファイル名、ハッシュ、DB件数が含まれるため、検証担当者のみに渡してください。子プロセスの長い出力やHTTP応答本文は記録しません。

### 実行順（通常配備と更新）

以下は同じ`$base`で**上から順に**実行します。`Inspect`と`DryRun`は状態を記録するだけで、配備スクリプトを呼び出さずHTTPも確認しません。`DryRun`は`setup-iis.ps1 -WhatIf`ではなく、`-DryRunAction`に指定した予定操作を報告するプレビューです。`Inspect`と`DryRun`のPASSは、実際の配備が安全・成功する保証ではありません。

```powershell
.\scripts\test-iis-lifecycle.ps1 @base -Scenario Inspect -ReportPath 'C:\LifecycleReports\inspect.json'
.\scripts\test-iis-lifecycle.ps1 @base -Scenario DryRun -DryRunAction Fresh -ReportPath 'C:\LifecycleReports\fresh-preview.json'
.\scripts\test-iis-lifecycle.ps1 @base -Scenario Fresh -AllowDestructive -ConfirmTarget $confirm `
  -ReportPath 'C:\LifecycleReports\fresh.json'
```

`Fresh`の前は対象Site・Pool、`InstallRoot`、`RollbackRoot`が存在しない状態にします。`Fresh`のPASSではSiteとPoolの起動、配置したリリース、ACL、DBスキーマ、`login.php`から`setup.php`への302などを確認します。この時点では初期管理者がいないため`verify-security.ps1`はSKIPです。続けて担当者が管理者専用のbootstrap秘密を受け取り、検証用`http://localhost/login.php`から初期管理者を作成し、ログインできることを[初期管理者の手順](deployment.md#3-初期管理者を作成する)に従って確認します。HTTP localhostの検証は通常HTTPホストでの#202受入と区別し、業務HTTPは[許容条件](deployment.md#http運用の許容条件と記録202)を満たす場合だけ選択します。ハーネスは秘密の読取・画面操作・ログインを代行しません。

```powershell
.\scripts\test-iis-lifecycle.ps1 @base -Scenario Repeat -AllowDestructive -ConfirmTarget $confirm `
  -ReportPath 'C:\LifecycleReports\repeat.json'
.\scripts\test-iis-lifecycle.ps1 @base -Scenario UpdateRollback -AllowDestructive -ConfirmTarget $confirm `
  -ReportPath 'C:\LifecycleReports\update-rollback.json'
.\scripts\test-iis-lifecycle.ps1 @base -Scenario Update -AllowDestructive -ConfirmTarget $confirm `
  -ReportPath 'C:\LifecycleReports\update.json'
```

`Repeat`は同じ`setup-iis.ps1`の再実行後に構成・ファイル・DBが変わらないことを、`UpdateRollback`は更新失敗後に開始前の状態へ戻ることを確認します。`UpdateRollback`は配布元を変更せず一時コピーの`public/login.php`だけをHTTP 503に差し替え、配備後のHTTP確認で失敗させます。`Repeat`・`UpdateRollback`・`Update`では`login.php`の200と`verify-security.ps1`の成功も確認します。`Update`は`$base.SourcePath`のリリースを適用します。旧版からの**DBスキーマ移行を試す場合**は、実行前に対象へ旧リリースと旧スキーマの合成DBを用意して外部へ退避し、`SourcePath`を新リリースへ設定してください。旧配置からの移行は対象外です。現行スキーマのDBで更新した場合、`database migration`はSKIPです。行数・版数の機械判定に加えて、合成データの内容・新規列の既定値・操作後の保存は人が確認します。

`Update` の `Data retained` は既存セッションを含む保存済みファイルの一致を確認し、HTTP 確認で生成する正規名の新規セッションだけを許可します。
`prior logs preserved` は旧ログの全バイトが更新後ログの先頭に保持されることを SHA-256 で確認します。
監査の `.security-window` が変化した場合は、必須キーがそろい、登録済みの追加キーだけが加わることを確認します。
既存キーについては、消失、時間窓の巻き戻り、同じ窓でのカウンターの減少を認めません。時間窓が進んだキーは、カウンターが 1 以上であることも確認します。
書き込み途中の `.security-window.tmp` は確定済みデータではなく、保持の照合対象に含めません。
旧ログの改変・短縮・消失や、変更済みログの先頭照合証拠がない場合は失敗です。以前の hash と長さだけの証跡を、正常追記の合格証拠に読み替えることはできません。

### 統合メニューと完全バックアップ／復元

他に Netarium 配備がない隔離 IIS で実行します。テスト中は外部リクエストを止め、同じリリースから取得した ZIP と、破棄できるデータを使ってください。
`Backup` と `Restore` は明示指定、`-AutoDiscover` 付きは稼働中の IIS からの検出経路です。引数なしに相当する検証でも、復元時は非対話実行に必要な `-Archive` を指定します。

```powershell
.\scripts\test-iis-lifecycle.ps1 @base -Scenario Backup -AutoDiscover `
  -AllowDestructive -ConfirmTarget $confirm -ReportPath 'C:\LifecycleReports\backup.json'
$archive = (Get-Content 'C:\LifecycleReports\backup.json' -Raw | ConvertFrom-Json).ArchiveCreated
.\scripts\test-iis-lifecycle.ps1 @base -Scenario MenuPreview `
  -ReportPath 'C:\LifecycleReports\menu-preview.json'
.\scripts\test-iis-lifecycle.ps1 @base -Scenario RestoreRollback -Archive $archive `
  -AllowDestructive -ConfirmTarget $confirm -ReportPath 'C:\LifecycleReports\restore-rollback.json'
.\scripts\test-iis-lifecycle.ps1 @base -Scenario Restore -AutoDiscover -Archive $archive `
  -AllowDestructive -ConfirmTarget $confirm -ReportPath 'C:\LifecycleReports\restore.json'
```

`MenuPreview` は管理者権限の Windows PowerShell で実行します。プレビューなので `-AllowDestructive` と `-ConfirmTarget` は不要です。
`MenuPreview` では5操作を選び、導入は既存の専用サイト、復元は取得した ZIP を選択します。撤去は一度 `[0] Cancel` を選び、再度開いて保持する側のプレビューを表示し、最後にメニューを終了します。
`RestoreRollback` では DB の配置後、次の配置を失敗させます。実行前に ZIP 取得時と異なるテストデータを用意し、失敗後は直前の DB・画像と IIS 状態が戻ること、`Restore` 後は ZIP の内容に切り替わることを確認します。
`Update`・`UpdateRollback`・`Uninstall` でも `-AutoDiscover` を使えます。これらの検証用配備は `<InstallRoot>-rollback` を使ってください。
`Uninstall`・`RemoveData` に外部バックアップを `-Archive` で渡すと、撤去前後で ZIP のハッシュが変わらないことも検証します。

通常撤去は**保持試験**です。`Uninstall`を実行するとSite・Poolと管理対象プログラムを撤去し、`data/`、`config/app.php`、rollback snapshotを保持します。残したデータも廃棄する場合は、同じ`$base`で続けて`RemoveData`を実行できます。`RemoveData`はSiteがまだ存在する専用配備から直接実行することもできますが、次の例はレビュー対象の「通常撤去→完全撤去」を順に確認します。撤去後の所有権は、Site・Pool・対象locationとプログラムがなく、残存設定の保存先が対象`InstallRoot\data`であることに加え、アンインストールスクリプトがrollback snapshotの所属を検査して確認します。確認できない場合はデータを削除せず停止します。

```powershell
.\scripts\test-iis-lifecycle.ps1 @base -Scenario DryRun -DryRunAction Uninstall `
  -ReportPath 'C:\LifecycleReports\uninstall-preview.json'
.\scripts\test-iis-lifecycle.ps1 @base -Scenario Uninstall -AllowDestructive -ConfirmTarget $confirm `
  -ReportPath 'C:\LifecycleReports\uninstall.json'
.\scripts\test-iis-lifecycle.ps1 @base -Scenario DryRun -DryRunAction RemoveData `
  -ReportPath 'C:\LifecycleReports\remove-preview.json'
.\scripts\test-iis-lifecycle.ps1 @base -Scenario RemoveData -AllowDestructive -ConfirmTarget $confirm `
  -RemoveData -ConfirmRemoveData 'REMOVE-DATA:Netarium-Lifecycle-74' `
  -ReportPath 'C:\LifecycleReports\remove-data.json'
```

`RemoveData`では保持していた`data/`、`config/`、rollback snapshotも削除します。サーバー外へ退避し、対象を再確認してから実行してください。管理対象外のファイルは保持されます。保持ファイルが残る場合、同じ`InstallRoot`で`Fresh`を再実行するには別途所有者を確認して整理する必要があります。

Application Poolの仮想アカウント用プロファイルは通常撤去では保持し、`RemoveData`で削除します。IISへの実リクエストでプロファイルを作成してから、通常撤去での保持、`-WhatIf`での保持、完全撤去後の`Win32_UserProfile`登録とプロファイルフォルダーの削除を確認してください。ロード中のプロファイルは削除せずエラーで停止します。解放後の再実行と、通常ユーザー・所有不明Poolのプロファイルが保持されることも確認します。詳細は[撤去手順](operations.md#アンインストール)を参照してください。

### 別の専用配備で試すセットアップ失敗

`SetupRollback`はSite・Pool、InstallRoot、RollbackRootが**すべて存在しない状態**で実行します。通常の`Fresh`と同じ対象には続けて実行せず、別の専用対象を使います。障害注入用の一時コピーを配置してHTTP 503でセットアップを失敗させ、Site・Pool・ファイル・DBの復元と他Siteへの非干渉を確認します。正常終了後もrollback snapshotが残るので、この対象で次に`Fresh`をするには事前の保全と整理が必要です。

```powershell
$failureBase = $base.Clone()
$failureBase.SiteName = 'Netarium-Lifecycle-74-Failure'
$failureBase.ApplicationPoolName = 'Netarium-Lifecycle-74-Failure'
$failureBase.InstallRoot = 'C:\LifecycleTest\failure-app'
$failureBase.RollbackRoot = 'C:\LifecycleTest\failure-rollback'
$failureConfirm = 'Netarium-Lifecycle-74-Failure/Netarium-Lifecycle-74-Failure/localhost'
.\scripts\test-iis-lifecycle.ps1 @failureBase -Scenario DryRun -DryRunAction SetupRollback `
  -ReportPath 'C:\LifecycleReports\setup-rollback-preview.json'
.\scripts\test-iis-lifecycle.ps1 @failureBase -Scenario SetupRollback -AllowDestructive -ConfirmTarget $failureConfirm `
  -ReportPath 'C:\LifecycleReports\setup-rollback.json'
```

### 証跡の再判定と人手確認

スナップショットを後で比較し直す場合は、**同じ実行で取得した**before/after JSONと元のシナリオ名を指定します。次の例は`UpdateRollback`の再判定で、`Compare`は配備スクリプトを実行しません。別の実行から取得したスナップショット同士は、FastCGIの引数・環境変数とPoolパスワードの照合値の鍵が異なるため比較できません。`Compare`はJSONの真正性を保証しません。

```powershell
.\scripts\test-iis-lifecycle.ps1 @base -Scenario Compare -CompareScenario UpdateRollback `
  -BeforeJson 'C:\LifecycleReports\update-rollback.before.json' `
  -AfterJson 'C:\LifecycleReports\update-rollback.after.json' `
  -ReportPath 'C:\LifecycleReports\update-rollback-compare.json'
```

`Rows`には`Scenario`、`Check`、`Result`（PASS / FAIL / SKIP）、`Expected`、`Actual`、`Timestamp`、`Error`があります。非干渉判定は証跡に記録したSite・Pool・Binding・Handler・location・FastCGIの属性を比較し、IIS全設定を検査するものではありません。IISがない開発端末では`powershell -ExecutionPolicy Bypass -File tests/iis-lifecycle.test.ps1`で非IISの判定ロジックを確認できますが、実機試験の代わりにはなりません。初期管理者の作成、実ブラウザでのログイン、UI表示・操作感、移行後のデータ内容の確認は[Issue #72](https://github.com/LGUG-jp/netarium/issues/72)・[Issue #73](https://github.com/LGUG-jp/netarium/issues/73)の受入記録へ残します。

## Phase 7責務移行の受入（#84）

7A/7B/7Cの当時の回帰ではAPI・スキーマ9・バックアップ形式6と#168の暫定認証条件を変えないことを確認しました。以下の配置・rollback観点は引き続き必要ですが、現行パスワードの受入は次節の#169仕様で行います。Windows Server/IIS・実ブラウザーの結果は [#72](https://github.com/LGUG-jp/netarium/issues/72)、版固定と未決事項の扱いは [#109](https://github.com/LGUG-jp/netarium/issues/109)へ記録します。

- 新規配備ではルートに`auth.php`・`database.php`を要求せず、`src/Services/Auth/`と`src/Core/DatabaseSchema.php`を含む新マニフェストでsetup・初期DB・初期admin・ログインが成立すること。
- 旧版更新では旧ルート2ファイルの存在・内容を開始前に記録し、snapshotのInventoryと実体へ退避された後に撤去されること。成功後のログイン・保存・CLI検査を確認すること。
- 旧版からの更新失敗ではsnapshotの旧ルート2ファイルが元の内容で復元され、旧bootstrapで起動できること。元から2ファイルがない新版のrollbackでは、これらが新たに作成されないこと。
- 自動／手動撤去では現行配布物と所有確認済みの旧配布物だけを削除し、既定のデータ・設定・snapshotと無関係な独自ファイルを保持すること。
- `.gitkeep`のない新規checkout・配布物でも、追跡済みSVGから`public/assets/icons/`の用途別ディレクトリを配備できること。通常更新・rollback後のアイコン表示、全損復旧後の図面・機器画像の認証配信も確認すること。
- 当時の12 Unicodeコードポイント以上／UTF-8 72バイト以内は#168の履歴です。現行は12～128コードポイント／512バイトであり、[Argon2idと明示移行](#argon2idと明示移行の受入16972)、[補完対策と初回変更](#パスワード補完対策と初回変更の受入17072)、[PWDB追加](#長さ適合pwdb辞書追加の受入20172)の各項目で受け入れます。

## 長さ適合PWDB辞書追加の受入（#201／#72）

これは実IIS／FastCGIでの未受入項目です。[固定出典と抽出条件](password-blocklist-research.md)、[運用手順](operations.md#補完対策の保守170)、[rollback条件](update.md#pwdb辞書追加後のrollback201)を前提とし、対象commit・OS／IIS／PHP・実行ID・worker構成と結果を#72へ記録します。生の候補値・入力秘密・ハッシュ・Cookieは証跡へ掲載しません。

1. fresh setup・更新後に標準 PWDB 本文・`pwdb-metadata.json` の固定 hash・件数と `check-install.php` 成功を確認する。NCSC 本文・専用 metadata の残置なし、`verify-security.ps1` で標準資材と追加 manifest の直接 URL が 403／404、対象 Pool 読取専用と Web 非公開性を確認する。
2. 全採用3,000値の共通検証による拒否、setup・利用者登録・本人変更・管理者再設定・復旧CLIでの代表値拒否と資格情報・世代・既存セッション不変を確認する。既存アカウントの同じ値によるログイン・現在値照合、部分一致のpassphrase・Unicode・空白保持を維持する。
3. 隔離配備で標準本文・metadata を個別に欠損／破損させ、全新規設定と `check-install.php` の拒否、既存ログイン・権限内利用の継続を確認する。任意追加辞書は未設定・正常登録・更新・明示解除と、本文／manifest の欠損・改変・件数不一致、入力容量／行数／文字制限、ACL 不備での拒否と失敗時の旧有効世代保持を確認する。
4. update・rollback 後の標準資材復元と、任意追加辞書の保持・専用 ACL・snapshot／完全バックアップ／Web ZIP への非混入を確認する。追加辞書の別系統保管と全損復旧前の復元を確認する。任意辞書を参照しない旧版へ戻す際は拒否範囲縮小の再開承認を残す。DB スキーマ・ZIP・既存ハッシュに辞書変更だけの移行がないことも確認する。
5. 実FastCGIで初回読込と設定要求の単発・承認された同時要求を分け、時間・p95・CPU・OS working set・worker数を記録する。CLIのPHPメモリや配列検索時間を実workerの性能保証にしない。OPcache等で旧実装が残る場合は対象Pool／workerの反映を確認する。

採用集合への拒否証拠を#132のM-08再評価へ渡し、歴史的頻度・網羅限界を残します。未実施をPASSとせず、ASVS全体準拠・#109の正式リリース承認とは分けます。

## Argon2idと明示移行の受入（#169／#72）

以下は実施すべき受入項目であり、測定・成功の記録ではありません。実IIS対応・性能・同時負荷、人による実ブラウザは未確認です。架空アカウントと隔離DBで実施し、実在DB・実利用者を試験対象にしません。

事前検査には`php scripts/check-password-runtime.php`と、配備対象の`php-cgi.exe -q -f <app>/scripts/check-password-runtime.php`を使用します。実Argon2id生成・正値／異末尾照合を行い、秘密を出力せずJSONの`sapi`、`algorithm`、`options`、`generation_ms`を記録します。setupのruntime preflightとupdateの変更前preflightもこの検査を使います。直接CGI実行はIIS FastCGIへのHTTP要求ではなく、次の実FastCGI受入を代替しません。

- CLIと実IIS FastCGIを別々に確認します。PHPビルド・版・読込設定・実行IDを記録し、`password_algos()`だけでなく初期cost（`memory_cost=19456` KiB、`time_cost=2`、`threads=1`）でgenerationとverifyを実行します。非対応／生成失敗でbcryptが作られず、保存・世代更新も確定しないことを確認します。
- 単発と同時認証を分けて、生成・照合・ログインの時間、p95、OS working set、CPU、同時要求数、FastCGI `maxInstances`、`activityTimeout`／`requestTimeout`を記録します。条件・時間／資源の受入基準は配備先承認で定めます。PHP `memory_limit`とOS working setを同一視せず、CLI測定からFastCGIの合格を推定しません。
- setup・登録・本人変更・管理者再設定・CLIで12／128／129コードポイント、512／513バイト、不正UTF-8・孤立サロゲート・NUL、前後空白・結合文字・絵文字、確認不一致を確認します。PHP／JSの判定順は不正Unicode→512バイト超→128コードポイント超→12未満→確認不一致です。trim・正規化・切り捨てがないこと、拒否時の入力保持と未更新を確認します。
- 先頭72バイトが同じ別末尾をArgon2idで拒否すること、旧bcryptのログイン成功でハッシュ・世代が変わらないこと、本人変更／管理者再設定／CLIで明示移行できることを確認します。変更・再設定後の旧セッション失効、新値での再ログインと保護APIも対象です。
- `allow_legacy_bcrypt=false`の適用は[認証設定切替の受入](#認証設定切替とopcacheの受入18572)に従い、旧bcryptのログイン・現在値と既存セッションの次保護要求の拒否、Argon2id利用継続、管理者再設定／緊急CLIの利用を確認します。`check-install.php`の停止済みを含む`legacy_bcrypt_users`と設定を記録し、v1.0.0前の原則は件数0かつ`false`とします。
- ZIP復元はusersを置換しないこと、全SQLite復元／rollbackは旧秘密・旧世代を復活させ得ることを区別します。停止・要求排出・セッション掃除・再移行を含めて確認します。Argon2id非対応旧PHPへのrollback不可、旧アプリのbcrypt再生成、旧コードの未知設定キー拒否と旧設定復元による移行期間再開も受入記録に残します。
- 人の実ブラウザでは近傍条件・全文エラー、狭幅／拡大、貼付け・自動入力・IME、入力保持、Tab／Enter・フォーカス・読み上げを確認します。継続利用者への影響と停止／削除の運用承認は試験成功で代替しません。

## 認証設定切替とOPcacheの受入（#185／#72）

実IISの反映時間・複数worker・timestamp検証無効時・他アプリへの影響は未検証です。以下を配備先と同じ構成の隔離IISで実施し、結果を#72へ記録します。[運用ガイド](operations.md#認証設定の適用とhttp-worker反映確認185)の保守承認・要求受付停止・排出・設定退避を前提とし、業務DBへ旧bcryptの試験利用者を追加しません。

### 反映方法とworkerの確認範囲

1. 全配備ノードのSite／Pool、PHP FastCGI application、`maxInstances`、稼働workerのPID／起動時刻、実行ID・PHP版・SAPI・読込INIを記録します。実HTTPでOPcacheの有効状態と`validate_timestamps`、`revalidate_freq`、`file_update_protection`、`file_cache`と関連設定を確認し、Pool／PHP／キャッシュを共有する他アプリと、再起動・無効化の影響範囲を照合します。CLI／直接CGIの診断は別証跡です。
2. 専用Poolの完全停止・旧FastCGI worker終了確認後の起動を第一候補にします。共有／永続キャッシュがある場合は配備先で反映方法を実証して承認し、他アプリの正常利用も確認します。通常のtimestamp検証有効条件に加え、検証無効の構成を使用する配備先ではその条件も確認します。未使用条件は理由付きN/Aとし、未実施をPASSにしません。CLIからの`opcache_reset()`、HTTPでの無効化関数の成功戻り値、Site停止、overlapped recycleだけでは反映完了の証拠にしません。
3. workerを識別するため、管理者だけが到達できる一時HTTP診断またはサーバー側の要求ログを使用します。一時診断では、実アプリと同じ`Config::create()`で評価した`allow_legacy_bcrypt`、OPcacheの必要項目、ノード・PIDと要求識別子だけを記録し、設定全体・`phpinfo()`・秘密・ハッシュ・Cookie・セッションIDを公開しません。観測のたびにキャッシュを無効化すると反映漏れを隠すため、診断と適用操作を分け、適用操作後の別要求で確認します。
4. 認証試験の要求識別子・ノード・PID／起動時刻を突き合わせ、全対象workerに下表の要求が到達した証跡を残します。ノードごとの確認と承認した同時要求で起動するworkerを含め、試験前後の対象一覧を照合します。新workerが増えた場合も確認します。到達先を制御・識別できない場合は全worker確認をSKIPとし、識別方法を整えるまで再開判定を保留します。要求回数だけから全worker到達を推定しません。

### 認証の切替シナリオ

切替前は合成bcrypt利用者とArgon2id利用者をadmin／viewerで用意し、`true`の評価値、新規ログインと権限内の`api.php?action=load`成功を確認します。旧bcryptの最初の保護要求が拒否されると`clearAuthenticationSession()`によりサーバー側セッションが破棄されます。同一セッションを使い回すと、先行workerによる破棄によって未反映workerまで単なるセッション不在で401となり、反映漏れを誤合格と判定する危険があります。そのため、切替前に対象worker数分以上の独立した旧bcryptログインセッション（別Cookie）を発行・保持し、設定適用時にセッションを消去しません。旧ハッシュ・認証世代がログインだけで更新されていないことも確認します。

一般受付停止・要求排出後に`false`を適用し、選んだ反映方法を実施します。試験要求だけを許可し、全対象workerで次を確認してから受付再開を判断します。

| 切替後の要求・観測 | 合格条件 |
| --- | --- |
| 実HTTPの設定評価 | `allow_legacy_bcrypt=false`。保存内容との一致を確認し、CLI診断とは区別する |
| 旧bcryptの切替前セッションで最初の`api.php?action=load` | HTTP 401。各workerへ未破棄の独立した切替前セッションCookieを提示し、設定評価による拒否を確認する。先行workerによるセッション破棄後の不在401を合格判定に流用しない |
| 旧bcryptの新規ログイン（別Cookie jar） | ログイン不成立、そのCookieで保護APIが401。CSRF不備・停止状態・ロックによる別理由の拒否で代替しない |
| 旧bcryptの現在値照合 | 旧方式の照合不成立。既存セッションの401で本人変更に到達できない場合は、別の隔離照合結果と区別して記録する |
| Argon2idの切替前セッション／新規ログイン | 既存セッションの保護APIが200かつ`ok:true`、新規ログイン後も同じ結果。viewerの編集拒否等の権限境界は維持する |
| 残存者の管理者再設定／admin緊急CLI | Argon2idへ明示移行でき、新値でログイン後に初回本人変更を経て権限内で利用できる |

件数ゼロの配備先では、停止済みを含む`legacy_bcrypt_users=0`と全workerの評価値・Argon2id利用を確認し、旧方式拒否は同じ構成の隔離IISの証跡を参照します。配備先で存在しない旧利用者の拒否を「実施済み」にせず、該当なしの理由と隔離試験の対象SHA・構成を記録します。

### 証跡と判定

#72へ対象SHA、実施者・日時、OS／IIS／PHP、OPcache設定・共有範囲、反映方法と承認、受付停止・排出・旧worker終了・起動の結果、worker別の評価値と認証結果、他アプリへの影響、PASS／FAIL／SKIP／N/Aと理由を残します。秘密を含む生ログ・CookieをIssueへ添付しません。一時診断と試験用アクセス許可を撤去し、外部から到達できないことを確認します。

値不一致・旧方式の成功・Argon2id利用障害はFAIL、worker未確認はSKIPで適用未完了とし、受付停止を維持します。実IISの影響が隔離cli-serverでの一時遅延より大きい場合は#185の重大度を再評価します。タグ固定前の扱いは#109、総合監査は#132で別判断とし、文書整備・#181のfixture分離・隔離HTTP成功を実IIS受入PASSとして転記しません。


## パスワード補完対策と初回変更の受入（#170／#72）

以下は未実施の実機受入項目です。ローカル自動テスト・HTTPスモークを実ブラウザ／IIS合格の代わりにしません。架空利用者・隔離DBで、実施日、OS／IIS／PHP、対象commit、結果、未合格項目を記録します。秘密・ハッシュ・実接続元をIssueへ添付しません。

1. **A／全設定経路**：setup・新規登録・本人変更・管理者再設定・recover-adminで長い頻出／既知漏えい値、Unicodeの全体反復、ユーザー名／Netarium由来を拒否し、通常の日本語・絵文字・空白・結合文字passphraseを保持すること。部分に単語を含むだけでは拒否しないこと。既存の弱い秘密のログインへ条件を遡及しないこと。12／128／129コードポイント、512／513バイトの試験値は全体反復と区別すること。
2. **非公開データ／障害**：fresh setup／updateで拒否リストとmetadataが`resources`へ配備され、実Application Poolから読取可能・書込不可であること。URL直指定は403／404。欠損・改変・不足metadataでは全設定を拒否し、check-installも失敗すること。原データを戻すと回復すること。閉域・外部通信なしで成立すること。
3. **B／実FastCGI並行**：同一利用者の別セッション・複数ブラウザ・複数workerで現在値を5回失敗し、6回目は正値でも照合を拒否すること。300秒経過、照合成功、管理者再設定、CLI復旧で解除すること。CSRF不正・新値不適合では秘密の照合を行わないこと。再設定との同時要求が世代不一致を拒否し、古い値で変更できないこと。
4. **横断試行／共有IP**：同じ接続元から300秒内5対象への少数失敗で監査警告が1回、同一対象の反復や正常ログインだけでは警告されないこと。NAT／プロキシ共用の他利用者が継続利用できること。転送ヘッダー偽装を採用せず、IIS・信頼境界ログで警告を照合すること。保持期間・保存件数・警告間隔・監査上限とログACL、HTTP上限／接続元制御によるDoS余地を評価すること。
5. **C／両権限と直接要求**：admin／viewerの新規発行・再設定・recover-admin、管理者の自己再設定で仮パスワードログイン→初回画面へ誘導されること。通常ページ・read／write／admin API・画像／投稿の直接要求を拒否すること。変更画面・変更APIとCSRF付きlogoutが使え、同じ秘密では解除できないこと。変更完了後は旧セッションが失効し、新値の再ログインで通常利用できること。既存利用者と初期setupは一律強制されないこと。
6. **人の画面確認**：新画面と既存setup／登録／変更／再設定で、password managerのcurrent／new補完、貼付け・IME、日本語・絵文字・前後空白、エラー全文、Tab／Enter・focus・読み上げ、狭幅／拡大を確認すること。完了後の再ログインとlogout、誤入力からの復旧が迷わず行えること。
7. **migration／復元／rollback**：schema 9→10 の認証移行、10→11 の画像 SHA 列追加、および 11〜15→16 の移行で既存利用者と保存データを保持すること。現行 Web ZIP は `netarium-config` 形式 1／schema16 とし、同一 MAJOR の正規の安定版 SemVer（source <= target）と対応元 schema11〜16 の元契約検証→変換→復元先契約の再検証を確認すること。逆方向・不正な版表記・未対応スキーマ・旧画像同梱形式 2〜7 を拒否し、Web 復元で画像実体・users・強制状態・制限・全セッションを変更しないこと。全 SQLite／snapshot では認証状態が巻き戻るため、停止・要求排出・対象セッション失効・状態再確認を行うこと。resources と ACL の退避／復元、旧アプリの新スキーマ拒否、同時点の旧 DB との復帰で A/B/C が失われる場合に承認なしで再開しないことを確認すること。
8. **性能・回帰**：約10万件の照合データ読み込みと再認証のSQLite writer保持を含め、Argon2idと通常業務の同時負荷・p95・working set・DB busy・FastCGI timeoutを測ること。既存ログイン5回／300秒、CSRF・idle／absolute timeout・認証世代失効を回帰確認すること。
9. **ログイン入力の保存境界（#194）**：隔離DBと自身のCSRFで、異なる256KiBユーザー名3件、51文字、短すぎる値、不正文字を送信します。通常と同じ認証失敗となり、ユーザー名欄への不適合値の再出力・監査への入力本体／秘密の記録がなく、`login_rate_limits`のキー総バイト数と`page_count × page_size`が増えないことを確認します。適合する3／50文字の通常ログイン、前後空白・大小文字、別Cookieでの5回／300秒ロック、成功時解除、実時間での期限解除を確認します。既存の長大行は一括削除・自動縮小しないため、更新前後の容量を記録し、既存行の期限清掃と新規保存の防御を区別します。

## ブラウザ内利用ガイドの受入（#89／#72）

AIは実ブラウザ・Headless Browserを起動していません。HTML・CSS・JavaScript・画像参照とDOM代替スモークの成功は、表示・操作感・読み上げ・IIS配信の受入を意味しません。人が広幅／1366×768／640px以下／320px程度／200%拡大／低高さで確認し、対象commit・ブラウザ・結果を[#72](https://github.com/LGUG-jp/netarium/issues/72)へ記録してください。

1. **キャプチャと図解**：7枚の文字・①の5領域番号・②の接続元固定・③の青い四隅・④の入力→確認・⑤の経路調整・⑥の個票編集とPing注意が読めること。③が最新版の架空庁舎図面であり、旧実在建物図面がないこと。自動保存の成功／競合分岐と仮パスワードの本人変更→再ログインが直感的に分かること。
2. **拡大と閉鎖**：クリック・Tab→Enterで7枚を開き、原寸の縦横スクロールを矢印キーでも操作できること。閉じる・背景・Escの全経路で起点へフォーカスが戻ること。Tab／Shift+Tabがダイアログ内を循環し、背景は操作不可、閉じる操作が画像スクロールで見切れないこと。
3. **目次**：左側に追従し、クリック・キーボードで8章と小見出しへ移動できること。アンカー移動直後に前項目へ強調が戻らず、現在項目と親章を青色・太字・下線で識別できること。小見出しは現在章だけ自動展開し、他章は折りたたみ、同じ章の小項目間移動では開いたままであること。展開状態を支援技術へ通知し、JavaScript無効時は全項目を読めること。低高さなどで目次が収まらない場合は現在項目が見えること。画像読み込み後・最下端・戻る／進む・URL fragmentで現在位置が適切なこと。HTTP配信とローカルファイルの双方で追従が起動すること。
4. **狭幅**：目次が上部の折りたたみに変わり、手動で開閉できること。本文・表・キャプション・SVG・画像拡大が本文幅を圧迫せず、狭幅・低高さでも情報を隠さないこと。
5. **Ping／SSHミニヘルプ**：右パネル「補足・状態」と機器個票「監視・疎通状態」から同じ説明を開けること。NGを停止と断定しない注意、Tab・Esc・親子スタック・起点復帰・未適用入力保持を確認。既存SSHヘルプも開閉できること。
6. **実画面との一致**：クイックスタートを管理者で通し、閲覧者の制限、接続・経路・台帳・一括編集・図面調整、未適用入力と上部保存の違い、CSV／構成情報 ZIP の範囲と `netarium-config` 形式 1／スキーマ 16、画像影響プレビューと機器 ID／ビュー ID を照合すること。同一 MAJOR 内の正規の安定版 SemVer（source <= target）と元スキーマ 11〜16 の検証・変換・再検証、逆方向・不正な版表記・未対応スキーマ・旧形式 2〜7 の拒否、Web 復元後のセッション保持と再読み込みを確認すること。パスワード条件・弱い値の拒否・初回変更対象と変更後の再ログインも確認すること。IIS で `assets/help/*.webp` が 200・`image/webp` で配信され、外部ネットワーク不要で読めること。

## 未接続カードを避ける自動経路の受入（#179／#72）

以下は人による実ブラウザの未確認項目です。合成fixtureの経路計算・DOM代替確認は、実画面の視認性や操作感の受入を代替しません。対象commit、ブラウザ版、機器・接続数、結果と画像を#72へ記録してください。

1. **4台・3接続**：R1–R2、L2–R2、R1–L3だけを接続し、#179の画像1相当の位置にL2を置きます。R1–R2の線がL2の名称・IP・状態を含むカード全体を避け、R1–L2の直接接続と誤読しないことを確認します。画像2相当にL2を移動した後、保存・再読込後も真の接続先まで追えることを確認します。
2. **配置と表示**：水平・垂直・反転・複数障害物、通常／縮小／拡大、IPあり・なしと各疎通状態で確認します。カード・選択枠と線の余白、線クリック、hover／selected、系統色、交差bridge／透過、接続一覧からのフォーカス、印刷を確認します。
3. **手動との切替**：手動経路がカードと重なっていても保存中間点を勝手に変更せず、端点移動だけが追従することを確認します。自動から手動調整への移行、区間ハンドルと折れ追加・削除、手動から自動へ戻した場合の回避も対象です。
4. **500／501本と大規模ビュー**：同じ4台を含む境界構成、2,000配置／5,000接続の疎・密配置で、再計算時間と操作応答を記録します。高速経路はID順の最大32本の衝突線を局所処理するため、後続線や2回の迂回で回避できない線では衝突が残ります。ローカル計算時間をブラウザ描画性能の保証にしません。
5. **残余衝突の対処**：端点そのものが他カードに覆われる配置、探索上限に達する配置を正常な接続表示と判定しません。既存の接続一覧・プロパティで両端を確認し、機器移動か手動経路調整で可読性を確保できるか確認します。衝突警告や選択時の端点強調は未実装の代替表示案として、実受入で必要性を判断します。カード前面への全線移動は採用していません。

## 任意起動の表示専用UIの受入（#182／#72）

以下は人による実ブラウザの未確認項目です。DOM代替スモークは実SVG geometry・表示・操作感・読み上げの受入を代替しません。起動操作と許可入力は実装担当へ共有された仕様に従い、具体的な隠し入力を業務ヘルプやIssue本文へ転載しません。対象commit、ブラウザ版、権限、画面寸法、接続数と結果を[#72](https://github.com/LGUG-jp/netarium/issues/72)へ記録してください。

1. **起動・遷移・閉鎖**：管理者／閲覧者で指定のロゴ操作から起動し、案内のキャンセル、入力画面への進行、×／Esc／背景／終了入力による閉鎖と再起動を確認します。Tab／Shift+Tabの循環、Enter／Spaceでのロゴ操作、入力へのフォーカス、閉鎖後のロゴへの復帰、背面操作の遮断も対象です。
2. **狭幅・タッチ・入力**：広幅／1366×768／640px以下／320px程度／200%拡大／低高さで、ロゴのタップ、画面内への収まり、見出し・閉じる操作・入力欄の到達性、コンソール内スクロールを確認します。案内・入力・演出中・閉鎖後の各段階で、ヘッダーと左パレットが隠れず、ステータスバー領域をダイアログが覆わないことも確認します。日本語IME、長文、HTML風文字列、履歴参照を含め、入力が実行や通信にならないことを確認します。
3. **一時演出**：接続あり・なし、手動経路、交差表示、パン・ズーム、多接続で、光点が連続経路に沿い構成図を視認できることを確認します。約5秒終了、連打、再描画、ビュー変更、別モーダル、途中閉鎖、モーション抑制の開始前／途中変更で演出が残らないことを確認します。
4. **非干渉・印刷**：起動前後で未適用入力、図面調整、選択、座標、接続経路・線色、保存状態を比較します。起動しない通常操作、Canvas編集、バックアップ、印刷プレビュー・印刷／PDF出力が従来どおりで、演出や補助UIが印刷へ混入しないことを確認します。応答性・見た目の評価はローカル回帰の成功だけで合格としません。

## 撤去と共有IIS保護の確認

隔離された専用Site環境と、別SiteがPoolまたはFastCGIを共用する環境の両方で、[撤去手順](operations.md#アンインストール)の`-WhatIf`、既定の保持、`-RemoveData`、非対話の`-Force`要件、手動撤去を確認します。Site限定`location`と他Site、共用Pool・FastCGI、証明書とDNSが保持されること、既存Binding方式では承認済みSiteのみが削除されることを記録します。実IISで確認していない範囲は実施済みとしません。

## 手動配備の確認

[手動配備・全損復旧ガイド](deployment-manual.md)を実環境で確認する場合は、隔離した検証IISでfresh installの成功、HTTP/HTTPS各Binding、IIS構成セクションがロックされた場合のSite限定設定、CLI・HTTP検査、バックアップZIPからの全損復旧、利用者再登録までを記録します。IIS、PHP FastCGI、ACL、DNS、証明書、実ブラウザでの最終確認は環境依存のため、コードベースやCLIだけで実施済みと判断しません。

## 全損復旧試験

全損復旧の実測は、[Issue #30](https://github.com/LGUG-jp/netarium/issues/30)で手順整備と区別して残された未実施事項です。Issueが完了済みであることや、同一ホストでの更新ロールバック成功は、空サーバへの全損復旧の合格を意味しません。実測結果と不足事項は[Issue #73](https://github.com/LGUG-jp/netarium/issues/73)の受入記録に残し、未実施項目をPASSにしません。

Web構成情報ZIPには画像実体・利用者・環境設定が含まれず、空サーバへの全損復旧試験をこれだけで完了できません。旧画像同梱形式2〜7の変換復元も現行では非対応です。画像実体・利用者を含む全損復旧試験にはサーバー管理者用の停止型完全バックアップCLI（`scripts/backup-full.ps1`／`scripts/restore-full.ps1`）を使用し、DB全体（利用者ハッシュ含む）と画像実体の一体復元およびセッション失効を確認します。実機・実IIS受入は#72、正式公開ゲートは#109で判断します。

現行 Web 契約の確認は、既存画像実体を置いた隔離環境で行います。
`netarium-config` 形式 1／スキーマ 16 の同一版復元と、同一 MAJOR 内の正規の安定版 SemVer（source <= target）・元スキーマ 11〜15 からの順方向復元を対象に、元契約検証→変換→復元先契約の再検証を確認します。
構成復元、画像の一致・欠損・不一致件数と対象機器 ID／ビュー ID、画像実体の SHA 不変、利用者・パスワード・全セッション保持を確認します。
旧形式 2〜7、逆方向復元、不正な版表記、未対応スキーマ・不正契約の拒否時に既存データが変わらないことも確認します。
この確認は全損復旧の成功とは扱いません。正本は [ADR 0004](decisions/0004-backup-version-compatibility.md)、全損時の制約は [運用ガイド](operations.md#サーバ全損からの再構築) と [手動配備ガイド](deployment-manual.md#8-全損時の制約とweb構成復元) を参照してください。

実施日、対象リリース、OS/IIS/PHP、実行コマンド、CLI・HTTPの結果、人による画面確認、着手から業務再開可能までの参考時間、手順上の不足、是正担当を受入記録に残します。証跡とバックアップは検証担当者だけがアクセスできる場所へ保管し、実データ・資格情報・証明書秘密鍵をIssueへ添付しません。試験で確認した不足は該当手順へ反映します。

## 保守状態・停止型CLI・容量拒否の受入（#246）

#246の実装に対する受入確認では、コード変更に伴う回帰テストの差分受入チェックと、実機環境（Windows Server、HTTPS、複数 FastCGI worker）での受入試験を厳密に区別して扱います。
既存環境での実測値を新コードの合格実績と見なしてはならず、未実施の項目は未検証として記録します。

### 1. 保守中の画面動作と専用拒否契約の受入

1. **専用拒否契約の検証**:
   - 保守作業中の Site に対し、元の `api.php` および `image_upload.php` への要求がリダイレクトされず直接 HTTP 404 で応答することを確認します。
   - Content-Type が `application/json` であること、および厳密に 5 つのキー（`ok: false`、`error_code: "NETARIUM_MAINTENANCE_REJECTED"`、`contract_version: 1`、`request_execution: "not_started"`、`operation_id`）のみを含む JSON であることを確認します。
   - `public/netarium-maintenance-<公開operationID>.json` の直接取得（HTTP 200）や通常 HTML の 404.0 を専用拒否と誤認しないことを確認します。
2. **画面側の入力保持と明示再開**:
   - 保守拒否を受信した際、ステータスバーに保守待機が表示され、未保存の入力、保存中に行われた後続編集、図面設定、新規仮 ID の pending 状態が保持されることを確認します。
   - 保守解除後も自動再送タイマーが起動しないこと、および上部「保存」ボタンを押すことで保持されていた内容が明示的に再開・保存されることを確認します。
   - 画面を再読み込み（リロード）した場合は下書きが破棄されるため、再読み込みを行わない運用手順を確認します。
3. **専用拒否と未確認（unknown）の分離**:
   - 通信切断、汎用的な 404 や 503、JSON パース失敗、未知契約の場合は「未実行」と推定せず、「? 未確認」として扱うことを確認します。
   - 「保存状態を確認」ボタンで最新状態と照合するまで、二重作成を防止するため新規作成（create）の再送が禁止されることを確認します。

### 2. 停止型CLIと保守シーケンス（A順序）の受入

1. **共通原子的保守ロックと他プロセス排他**:
   - `backup-full.ps1`、`restore-full.ps1`、`update.ps1` が共通のロックファイル（`ProgramData\Netarium\maintenance\<InstallRootハッシュ>\owner.lock`）を取得し、並行実行された別の CLI を即座に拒否することを確認します。
   - バックアップ処理では、サイト再開後のオフライン ZIP 圧縮完了までロックを保持することを確認します。
2. **保守シーケンス（A順序）の検証**:
   - ロック取得 → IIS 設定退避（`journal.json`） → `.php` 拒否設置（RequestFiltering / httpErrors 404.7 / no-store） → 実効プローブ成立待機 → 既処理要求排出（`-DrainTimeoutSeconds`） → `OperationGate` 排他取得 → Site/Pool 停止 → 処理実行 → 元状態・元 IIS 設定復旧の順序で進行することを確認します。
   - 実効プローブにおいて、全バインディングに対する確認、30 秒の固定タイムアウト、各要求 3 秒、および契約内容の完全一致を確認します。
3. **Site と Pool の 4 初期状態の復元**:
   - Started/Started、Started/Stopped、Stopped/Started、Stopped/Stopped の 4 通りの稼働状態で CLI を実行し、完了後に開始前の状態へ正確に戻ることを確認します。
   - 停止対象の Site や Pool をプローブのために起動しないこと、および SiteStarted/PoolStopped ではプローブをスキップしつつ設定退避と排出を正常に行うことを確認します。
4. **他者所有保護と手動復旧の検証**:
   - IIS 設定の外部変更や他プロセスによる変更競合を検知した際、復旧を安全拒否して停止状態を維持することを確認します。
   - 異常終了時に `Repair-NetariumMaintenance -InstallRoot <root>` で手動復旧できること、およびデータ変更中（`mutating`）に中断した場合は手動データ確認後に `-DataSafetyConfirmed` を指定しなければ復旧できないことを確認します。
   - ジャーナルやロックファイルの手動削除を禁止する運用を確認します。

### 3. 容量拒否と未検証事項の明確化

1. **容量超過拒否（413.1 と 404.7）の検証**:
   - 画像アップロード専用 URL（`image_upload.php`）に対し、31 MiB を超過する要求が通常運用時および保守解除後に HTTP 413（IIS 413.1）で拒否されることを確認します。
   - 保守作業中は RequestFiltering の `.php` 拒否により HTTP 404（IIS 404.7、専用 JSON 拒否）が優先して返ることを確認します。
   - `public/web.config` に保持された 404.13 マッピングについて、実環境での 404.13 実応答は未検証であることを記録します。
2. **受入ステータスと未検証環境の記録**:
   - 本チケット（#246）で実施したユニットテストや隔離環境回帰テストの PASS 実績を記録します。
   - 本番相当の Windows Server 実機環境、本物のサーバー証明書を用いた HTTPS 実環境、および複数 FastCGI worker 環境での総合受入は未実施（未検証）であることを明記し、安易に合格と判定しません。

## 容量と時間閾値の再確認

性能に影響する変更後や容量上限を変更する場合は、`scripts/benchmark-performance.php`を用いた測定と実IISでの処理時間・メモリ・ディスク容量の確認を行い、[配備ガイドの暫定最低閾値](deployment.md#暫定最低閾値と運用マージン)を再評価します。実測値と理論上の所要時間を区別して記録します。
