# オフラインパスワード辞書の長さ適合コーパス調査・追加採用（#201）

> 本文の比較・測定は #201 採用時点の履歴です。#254 により NCSC 本文・専用 metadata の同梱と必須検証は廃止しました。現行は固定 PWDB 3,000 件と管理者の任意追加辞書です。[現行運用](operations.md#任意追加辞書)を参照してください。過去の併用件数や権利調査を現行配布の説明には使いません。

## 調査結果と採否の境界

2026-10-14に、最新main `cf000db41b988d344a430529ba54de0c44b1e556`を基点として調査した。同日の依頼者承認に基づき、現行NCSC辞書を維持して、PWDB固定版の頻度順リストから抽出する長さ等に適合する上位3,000照合値を追加採用した。原配布元のMITライセンスとSecLists再配布物とのバイト一致を確認し、抽出物は42,175バイトだった。

2026-10-13の[#201](https://github.com/LGUG-jp/netarium/issues/201)の調査採用だけでは同梱を行わず、2026-10-14の[別途追加採用承認](https://github.com/LGUG-jp/netarium/issues/201#issuecomment-6155927038)後に`pwdb-policy-top-3000.txt`と`pwdb-metadata.json`を同梱した。`PasswordBlocklist`は両辞書の固定hash・件数・形式・metadata・両MITライセンス本文hashを検証し、片側異常やライセンス改変で新規設定を拒否する。最低12文字・文字種任意・Argon2id・オフライン方式、既存ログイン／現在値照合は維持する。実在アカウント・DB・入力秘密は取得せず、本文にも候補の平文値を掲載しない。ローカル実装はmain反映・実機受入・正式リリース承認とは別である。

### 追加実装の直接検証

修正前の実クラスへ採用集合の全3,000値を渡すと840値拒否・2,160値受理だった。修正後の隔離PHP HTTP／CLIスモークは59判定成功し、共通検証で全3,000値を拒否した。setup・登録・本人変更・管理者再設定・recover-adminの拒否、拒否時の資格情報・世代・セッション維持、既存アカウントの同じ値でのログイン／現在値照合、Unicode・部分一致のpassphrase、追加資材の欠損／破損時拒否、復元後の設定・check-install成功を確認した。

初回スモークは、別ケースでの成功ログインによる`last_login_at`更新まで「拒否時不変」の共通基準へ含めたため停止した。拒否直前ごとの全users行を基準に修正した。次の実行では、既存TestServerが作らない`uploads/device_images`を必要とするcheck-installの正常系が停止した。隔離スモークの必要ディレクトリを追加して59判定成功となった。製品コード・試験期待値・timeoutは緩和していない。

両本文のASCII重複除去後の和集合は100,077照合キー、長さ等に適合する和集合は3,527キーである。既存NCSCは変更せず、追加集合にはそのうち670キーが重複する。以下の容量・速度の比較モデルと「現行のみ」の実クラス値は、追加前の採用判断用測定として区別する。

## 現行辞書とASVSとの差

[ASVS 5.0.0の6.2.4](https://github.com/OWASP/ASVS/blob/v5.0.0/5.0/en/0x15-V6-Authentication.md#v62-password-security)は、登録・変更時の候補を、アプリのポリシーに合う上位3,000件以上の集合と照合することを求める。辞書全体の件数、全体反復・利用者名・製品名の拒否規則だけでは、この頻度順位付き集合の検証を代替できない。

追加前のNCSC辞書はLF統一後835,538バイト、99,840行（空行1）、ASCII大小文字の重複除去後97,747照合値で、固定SHA-256と一致し実クラスの`isAvailable()`も成功した。Windows checkout上ではCRLFにより935,378バイトであり、配布元のLF容量と区別する。長さ等に適合する行は1,212、重複除去後は1,197であり、#132 M-08への追加対策が必要だった。

ここでいう「適合」は`CredentialValidation.php`の構造条件、すなわち有効UTF-8、NULなし、12〜128 Unicodeコードポイント、最大512バイトを指す。辞書自体や反復規則による拒否を先に除外しない。全体の認証強度、6.2.12の漏えい対策、ASVS Level 2全体の準拠判定とは別である。

## 候補の出典・頻度順位・ライセンス

SecListsの取得基準はcommit `3a5f62f0e18a1b8a36b25399aff0077f3706e5af`（2026-10-13）。以下のファイル名は`Passwords/Common-Credentials/`配下を指す。

| 候補 | 出典と頻度順位の根拠 | ライセンス・制約 | 更新負担と判断 |
| --- | --- | --- | --- |
| PWDB上位100万行：`Pwdb_top-1000000.txt` | Ata Hakçılの[PWDB原配布元](https://github.com/ignis-sec/Pwdb-Public/tree/9b53917431ed5cd57cd6cbec8c3a19cf9a5cd8dd)。[README](https://github.com/ignis-sec/Pwdb-Public/blob/9b53917431ed5cd57cd6cbec8c3a19cf9a5cd8dd/README.md)は10億件超の漏えい資格情報を集計し、頻出上位100万件・1,000行等として説明する。[SecLists配布物](https://github.com/danielmiessler/SecLists/blob/3a5f62f0e18a1b8a36b25399aff0077f3706e5af/Passwords/Common-Credentials/Pwdb_top-1000000.txt)は原配布元の`wordlists/ignis-1M.txt`と完全一致 | [原配布元MIT](https://github.com/ignis-sec/Pwdb-Public/blob/9b53917431ed5cd57cd6cbec8c3a19cf9a5cd8dd/LICENSE)：Copyright (c) 2020 Ata Hakçıl。[SecLists MIT](https://github.com/danielmiessler/SecLists/blob/3a5f62f0e18a1b8a36b25399aff0077f3706e5af/LICENSE)も確認。採用時は両方の表示・本文を保持する | 原配布元の確認commitは2020-07-01。READMEは10億資格情報単位での更新方針を記すが、定期更新の保証はない。歴史的補完として推奨。現在・日本語利用者全体の頻度を保証しない |
| Xato上位100万行：`xato-net-10-million-passwords-1000000.txt` | Mark Burnettの2015年公開資料に由来。[SecLists README](https://github.com/danielmiessler/SecLists/blob/3a5f62f0e18a1b8a36b25399aff0077f3706e5af/Passwords/Common-Credentials/README.md)は全版を頻度降順の5,189,454値と説明する。[100万行版](https://github.com/danielmiessler/SecLists/blob/3a5f62f0e18a1b8a36b25399aff0077f3706e5af/Passwords/Common-Credentials/xato-net-10-million-passwords-1000000.txt)は全版の先頭バイト列と完全一致 | SecLists MIT。ただし[原発表の保存版](https://web.archive.org/web/20150211131735/https://xato.net/passwords/ten-million-passwords/)にはpublic domain宣言と「ACADEMIC AND RESEARCH PURPOSES」限定文が併存する。アプリ同梱に使えると本調査だけでは断定しない | 取得約8.6MB、更新周期の保証なし。採用前に用途・再配布条件を判断する必要があるため、PWDBより優先しない |
| Xato全版：`xato-net-10-million-passwords.txt` | [全版](https://github.com/danielmiessler/SecLists/blob/3a5f62f0e18a1b8a36b25399aff0077f3706e5af/Passwords/Common-Credentials/xato-net-10-million-passwords.txt)。出典と順位は100万行版と同じ | 100万行版と同じ制約 | 取得約48.3MB。今回の適合上位3,000照合値は100万行版とバイト一致するため、この目的では全版を取得・同梱する利点がない |

順位は公開ファイルの行順を使い、各値の出現回数を今回再集計したものではない。ASCII大小文字が異なる値は最初に現れた行を代表とし、頻度を合算して新しい順位を作らない。異なるコーパス同士の頻度順位も合成しない。PWDBは原配布元との一致を確認したが、元の漏えい資格情報や上位100万件全体の出現回数の再監査は行っていない。

### HIBP Pwned Passwordsを今回の長さ補完に使わない理由

[HIBP公式](https://haveibeenpwned.com/Passwords)は全コーパスのオフライン利用を案内する。[API仕様](https://haveibeenpwned.com/API/v3#PwnedPasswords)ではUTF-8入力のSHA-1／NTLMと出現回数を配布し、[Pwned Passwords APIにライセンス・帰属表示要件はない](https://haveibeenpwned.com/API/v3#License)。Breach／Paste APIのCC BY 4.0や、[downloaderのBSD-3-Clause](https://github.com/HaveIBeenPwned/PwnedPasswordsDownloader)と区別する。

ハッシュと出現回数だけでは元入力のコードポイント数・NUL・バイト数を判定できないため、長さ適合の上位3,000件を直接抽出できない。復元・クラッキングは行わない。公式downloaderは全1,048,576 prefixの取得と、directory形式のETag差分更新を提供するが、閉域へ渡す全量の検証・保存・索引・更新責任が増える。今回全量取得や容量・照合負荷の実測は行っておらず、数億件という公式規模説明をNetariumの実測値としない。現行の平文辞書・ASCII照合にそのまま足せる資材でもないため、今回の補完候補には推奨しない。オンライン照会を必須化する提案ではない。

## 長さ適合件数と上位3,000照合値の実測

CRLFだけをLFへ統一し、行末区切りを除く各値の空白・大小文字・Unicode表記は保持した。適合行を元順位順に走査し、ASCII A〜Zだけを小文字化したキーで重複除去する。最初の3,000キーを選ぶ。ランダム生成、語の連結、suffix追加による件数補充は行っていない。

| コーパス | LF容量（byte） | 行数 | 適合行数 | 適合照合値数 | 3,000値目の元行番号 |
| --- | ---: | ---: | ---: | ---: | ---: |
| 現行NCSC | 835,538 | 99,840 | 1,212 | 1,197 | 到達しない |
| Xato上位100万行 | 8,557,632 | 1,000,000 | 46,296 | 46,146 | 314,434 |
| Xato全版 | 48,312,893 | 5,189,454 | 516,653 | 515,286 | 314,434 |
| PWDB上位100万行 | 8,755,171 | 1,000,000 | 31,116 | 29,954 | 195,756 |

すべての取得物で不正UTF-8・NUL・128コードポイント超・512バイト超は0行だった。NCSC・Xato両版は空行1、PWDBは空行0。空行も12文字未満に含めた。Xato全版の「unique」は配布元の説明であり、ASCII大小文字を同一視するNetariumの件数とは異なる。

| 抽出集合 | LF容量（byte） | 現行辞書と重なる値 | 現行辞書への新規値 | 現行の辞書・反復・製品名規則で拒否済み（利用者名なし） | 現行では拒否されない値 |
| --- | ---: | ---: | ---: | ---: | ---: |
| Xato適合上位3,000 | 41,661 | 456 | 2,544 | 647 | 2,353 |
| PWDB適合上位3,000 | 42,175 | 670 | 2,330 | 840 | 2,160 |

利用者名由来の拒否は個別利用者に依存するため、この比較では空の利用者名を渡した。PWDBの2,160値は現行で受理され得る構造適合値であり、採用すると新規設定の受理条件が変わる。既存ハッシュ・ログイン・現在値照合への再適用や既存利用者の自動停止は行わない。

### 取得物の固定識別子

SecLists取得物はGitHub contentsのsizeとGit blob SHA-1（`blob <byte数>\0`＋原バイト列）を検証した。SHA-256は全バイトを取得して計算した。候補3ファイルはいずれもLFであり、原バイトとLF統一後のハッシュは同じ。

| ファイル | Git blob SHA-1 | SHA-256 |
| --- | --- | --- |
| Xato上位100万行 | `e5e73232c8f4f53edfe9c0fd699f415da8a336e3` | `424a3e03a17df0a2bc2b3ca749d81b04e79d59cb7aeec8876a5a3f308d0caf51` |
| Xato全版 | `c0f64d0b17b457c0add5127d60b9c641db13714d` | `c95989fecfae9c91aa9f5c730344d5cabd6335bb094c9c60aba16bf1742a72fe` |
| PWDB上位100万行 | `99665aeb16c221dfb9a258e39dd58fa37116cfdd` | `e9a88f67aafe65496682dc374559ee714e978bee50314767494c3e37a18c9fc8` |

調査用抽出物は、原文の代表行を元順位順にLFで連結し、末尾LFを付けた。Xato両版の抽出SHA-256は`063a5c633f5775bd593a7b6f597d0ec7b06241f62b6a4ead381408daea6d2d21`、PWDBは`6906f8fd73b71d8ae3827876c539c216f3e42a163f712c06d9493464ce992de7`。これらは採用済み資材の識別子ではない。

### 再集計の条件

以下の核となる処理を、ファイル全件に対して実行した。`$data`には取得物の全バイトを読み込む。出力は件数・順位・容量・ハッシュだけとし、候補の平文を出さない。

```php
$data = str_replace("\r\n", "\n", $data);
$lines = explode("\n", $data);
if (str_ends_with($data, "\n")) {
    array_pop($lines); // 末尾の区切りだけを除く。資料中の空行は保持する。
}
$seen = [];
$top = [];
$eligibleLines = 0;
$rank3000 = null;
foreach ($lines as $i => $value) {
    if (preg_match('/\A[^\x00]*\z/u', $value) !== 1 || strlen($value) > 512) {
        continue;
    }
    $length = preg_match_all('/./us', $value);
    if ($length < 12 || $length > 128) {
        continue;
    }
    $eligibleLines++;
    $key = strtr($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    if (isset($seen[$key])) {
        continue;
    }
    $seen[$key] = true;
    if (count($top) < 3000) {
        $top[] = $value;
        if (count($top) === 3000) {
            $rank3000 = $i + 1;
        }
    }
}
// count($seen): 適合照合値数。$top: 調査用の元順位順代表行。
```

PHP 8.5.10 CLIで全4資料を集計し、独立したJavaScript実装（UTF-8 fatal decode、コードポイント反復、ASCII限定小文字化）でも行数・適合行数・適合照合値数・3,000値目の行番号が全資料で一致した。Xato100万行版が全版の完全なprefixであること、両版の抽出物がバイト一致すること、PWDBが原配布元commit `9b53917431ed5cd57cd6cbec8c3a19cf9a5cd8dd`の`ignis-1M.txt`と一致することも確認した。

## 容量と照合負荷

Windows x64／PHP 8.5.10 CLI、CLI OPcache無効、各条件で独立プロセス5回を順次実行した。モデルは現行NCSCのLF統一・固定SHA・行数検証・ASCIIキー配列構築に、調査用3,000行の追加読込とキー挿入を加えたもの。追加資材のmetadata・固定ハッシュ検査は未実装であり、将来の製品性能を保証する値ではない。

| 測定対象 | 読込・構築中央値（ms） | 最大（ms） | 構築後の保持メモリ増分（byte） | プロセス内PHP peak（byte） |
| --- | ---: | ---: | ---: | ---: |
| 実`PasswordBlocklist`（現行のみ） | 42.4762 | 46.2377 | 9,207,176 | 19,625,640 |
| 現行のみの構築モデル | 28.6679 | 33.1820 | 9,206,744 | 19,614,720 |
| 現行＋Xato3,000値モデル | 28.3151 | 30.8048 | 9,306,424 | 19,614,840 |
| 現行＋PWDB3,000値モデル | 28.3863 | 31.6446 | 9,297,368 | 19,614,792 |

実クラスとモデルは処理が異なり、その時間差を性能改善と解釈しない。モデルのPWDB追加による保持増分は90,624バイト、照合キーは97,747→100,077だった。PHPの`memory_get_usage(false)`／`memory_get_peak_usage(false)`を使い、OS working setやFastCGI worker数倍の実使用量とは区別する。peakは追加前の現行辞書構築が支配しており、追加容量ゼロの証拠ではない。

モデルの`isset`でhit／miss各10,000回、合計20,000照合を測ると、現行中央値0.2660ms、Xato追加0.2596ms、PWDB追加0.3984msだった。これは配列検索だけの計測であり、ASCII変換・反復規則・HTTP・Argon2id・同時要求を含まない。差が小さく、性能向上・劣化の合否は判定しない。実クラスは5回とも利用可、合成passphraseの受理と全体反復の拒否を確認した。候補集合については全件を実クラスへ渡し、前節の拒否済み件数を測った。

別の実クラススモークでも、正常辞書での合成値の受理・反復拒否と、存在しない資材ディレクトリでの利用不可・設定拒否を確認した。変更2文書のローカルファイル参照6件はすべて存在した。これらは現行方式の確認であり、未実装の追加資材のfail-closedを実証したものではない。

配布量は調査元PWDB約8.8MBと、同梱する抽出資材約42KBを区別する。候補全100万件やXato全版を実行時の配列へ入れる負荷は測っていない。上記比較は製品コードを変更する前の採用判断用測定であり、追加実装の回帰・配備検査の結果と初回失敗は[開発ガイド](development.md#長さ適合pwdb辞書の追加201)へ記録した。実IIS／FastCGI、実ブラウザ、同時負荷、PHP全回帰は未実施であり、採用・ローカル実装完了を実機受入成功としない。

## 採用に基づく更新・配備責任

更新責任はリリース資材管理者、配備先検査と再開判断は配備先責任者が担う。以下は継続保守の手順であり、実機受入の成功記録ではない。

1. 採用した PWDB 固定版・適合上位 3,000 照合値と、原配布元・再配布元の両ライセンス表示・本文を保持する。NCSC は現行配布に含めない。調査時の最新版というだけで自動追従しない。
2. 更新担当者は原配布元・SecListsの変更、順位説明、ライセンス、資材の健全性を確認する。固定commit・blob・SHA-256・構造適合件数・抽出条件・原順位と抽出ハッシュを記録し、新規値と削除値の件数・容量・拒否条件への影響をPRでレビューする。歴史的辞書の更新が止まっている場合も、未漏えいや現在の頻度を保証しないことを明記する。
3. 追加資材もWeb公開領域外・読取専用とし、欠損・改変・metadata不一致では新規設定をfail-closedにする。`check-install.php`、配備manifest、fresh／update／rollback、資材の固定定数と関連する挙動回帰を同時に整合させる。現行資材だけに黙って戻るfallbackや実行時のネットワーク取得は加えない。
4. 全新規設定経路で採用集合の全値を拒否し、部分一致のpassphrase・Unicode／空白保持・既存ログイン／現在値照合・拒否時の資格情報不変を確認する。実FastCGIで単発・複数workerの時間、メモリ、配備・欠損・rollbackを#72へ記録する。

## #132／#109への引継ぎ

- [#132](https://github.com/LGUG-jp/netarium/issues/132)：M-08の適合1,197値という不足に対し、承認した頻度順の適合上位3,000値を追加し、全件拒否・各設定経路の証拠を再評価へ渡す。ローカルの実装・件数・拒否確認だけでASVS全体準拠・総合監査完了としない。
- [#109](https://github.com/LGUG-jp/netarium/issues/109)：PWDB追加採用は決定済みであり、現行維持と不足受容は今回選ばなかった。残る条件はmain反映、実FastCGIの時間・メモリ・複数worker、実環境での非公開URL/ACL受入、M-08再評価と正式リリース判断である。
- #201・#132・#109はローカル実装だけではクローズしない。既存`v0.3.0`タグ、版番号、DBスキーマ、バックアップ形式、既存利用者は変更しない。
