# Architecture Decision Records

設計上の選択肢が複数あり、将来の保守・互換性・運用へ影響する決定を記録します。通常の実装メモやIssueの進捗はADRにしません。

ADRは決定時の背景と判断を残す履歴であり、現在の機能一覧や作業進捗を示すものではありません。現行構造は[アーキテクチャ](../architecture.md)、操作・配備手順は各ガイドを参照してください。`Proposed`は承認済みの決定を意味しません。実装の有無だけを理由に状態を変更しません。

> **注記（Issue/PR 番号について）**: `0001`〜`0010` の各 ADR 内に記載されている Issue/PR 番号（`#番号`）およびリンクは、アーカイブ済みの旧開発リポジトリ（`LGUG-jp/netarium-dev`）における当時の番号であり、現行の公開リポジトリ（`LGUG-jp/netarium`）の同番号とは異なります。

## 対象例

- DBスキーマの大きな変更と移行方針
- バックアップ形式、保存形式、互換性方針
- 認証・権限・通信に関する方針
- モノリスの分割単位や新たな外部依存の採用

## 手順

1. `0000-template.md`をコピーします。
2. 次の連番と短い英小文字の名前で保存します。例: `0001-backup-format.md`
3. Pull Requestでレビューし、採用後はステータスを`Accepted`にします。
4. 方針を置き換える場合は、新しいADRから旧ADRを参照します。旧ADRは削除せず`Superseded`にします。

## 決定記録一覧

| ADR | タイトル | 状態 | 補足 |
|---|---|---|---|
| [0001](0001-codebase-refactoring-and-responsibility-separation.md) | コードベースの責務分割、ディレクトリ構造刷新、およびUI/UX改善計画 | Accepted | 旧Phase表・旧図は履歴。現行構成は[アーキテクチャ](../architecture.md) |
| [0002](0002-user-management-and-auth-revocation.md) | 利用者管理と認証失効の方式 | Accepted | 並行ログイン制限、昇格時セッション維持の見送り根拠を含む |
| [0003](0003-backup-capacity-policy.md) | 登録・バックアップ・復元の容量契約 | Accepted | Web ZIP は 24 MiB／展開後 64 MiB／2 ファイル。画像全体一律上限は撤去済み |
| [0004](0004-backup-version-compatibility.md) | Web構成情報ZIPの形式・互換・安全契約 | Accepted | 現行 `netarium-config` 形式 1 の正本 |
| [0005](0005-resource-scoped-saving.md) | 機器・ビュー単位の保存と世代の非再利用 | Accepted | 保存・競合制御の現行詳細は[アーキテクチャ](../architecture.md#保存と競合制御) |
| [0006](0006-image-upload-and-display-policy.md) | 画像投稿の制限と表示用写真の縮小 | Accepted | 図面部分は ADR 0007、旧画像同梱復元は ADR 0004 で置換 |
| [0007](0007-floor-plan-conversion.md) | 高解像度図面の入力と保存用変換 | Accepted | 図面の入力・保存契約と自動縮小 |
| [0008](0008-password-policy.md) | パスワード文字数・Argon2id保存と補完対策 | Accepted | 標準必須 PWDB 3,000 件と任意追加辞書へ移行済み（NCSC 本文非同梱） |
| [0009](0009-initial-admin-bootstrap.md) | 初期管理者登録のbootstrap秘密と一回登録 | Accepted | 配備時の bootstrap 秘密と一回登録契約 |
| [0010](0010-snapshot-confidentiality.md) | 配備スナップショットの秘密保護と実行時領域の読取制限 | Accepted | DPAPI LocalMachine と管理者専用 ACL |

## 運用上の注意と過去の照合記録

- 実装済みであることだけを理由にステータスを `Accepted` へ変更しません。必要な設計承認を経て更新し、置換された ADR は削除せず `Superseded` の履歴として保持します。
- 現行の動作契約は [アーキテクチャ](../architecture.md)、リリース判定やセキュリティレビューの基準点・残余リスク管理は [リリース手順](../release.md) を正本とします。
- 2026-10-11 時点の Phase 7C 棚卸しにおける採否整理と v0.3.0 前の追跡記録は履歴として扱います。経緯は [文書案内の棚卸し記録](../README.md#文書の正本とphase-7c棚卸し84) および該当 Issue・PR を参照してください。
