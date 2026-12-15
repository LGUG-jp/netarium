# Netarium Design References

このディレクトリには、Netariumのブランドロゴ・アイコン・背景のデザイン原案を保存する。

これらのPNGはSVG制作時の視覚的リファレンスであり、アプリケーションから直接参照する正式UI資産ではない。

正式UI資産は `assets/icons/` および `assets/backgrounds/` 配下のSVGを使用する。リポジトリ上の保存先は [`public/assets/icons/`](../../public/assets/icons/) と [`public/assets/backgrounds/`](../../public/assets/backgrounds/) とする。

PNGは添付原案を再圧縮・縮小せず保存する。画面表示用の `assets/icons/` へ配置したり、SVG内部へラスター画像として埋め込んだりしない。

## 構成

- `brand/`
  Netariumブランドロゴ、サービスマーク等のデザインリファレンス
- `icons/`
  ネットワーク機器、ツールバー等のアイコンデザインリファレンス
- `backgrounds/`
  認証・初期セットアップ等の装飾背景のデザインリファレンス

## デザイン原案

- [Netarium Brand Reference](./brand/netarium-brand-reference.png)
  Primary Logo、Brand Mark、Compact Mark、Monochrome、Color Paletteを確認するための原案。
- [Network Device Icon Reference](./icons/network-device-icon-reference.png)
  L2 Switch、L3 Switch、Router、Access Point、Firewall、Server、Printer、PC、Other の 9 種類を含む原案。機器アイコン全体の色、線幅、丸み、立体感、影、視覚的重量を確認する。
- [Toolbar Icon Reference](./icons/toolbar-icon-reference.png)
  上部ヘッダー7種と左サイドツール9種を含む原案。左サイドツールはSelect、Place、Wiring、Ping、List、Floor Plan、Memo、Print、Shelfを含む。棚板の配信資産は指定された[`toolbar/shelf.svg`](../../public/assets/icons/toolbar/shelf.svg)を使用する。
- [Authentication Network Background Reference](./backgrounds/auth-network-reference.png)
  #156で承認されたログイン・初期セットアップ共通背景の原案。左右の点・接続線、中央の余白、緑・橙・紫・青の少数ノードを参照する。配信資産は[`auth-network.svg`](../../public/assets/backgrounds/auth-network.svg)で、PNGは配信しない。

## 関連文書

- [Netariumについて](../about.md): プロダクトコンセプト、名称の由来、ロゴ・ブランド資産の意図と使い分け
- [デザインガイドライン](../design-guidelines.md): UI設計の基本方針、操作語彙、ボタン階層、セマンティックカラー、アイコン資産規律

## 関連Issue

- [#125](https://github.com/LGUG-jp/netarium/issues/125) design: オリジナルアイコンセットをSVG資産として整備する
- [#124](https://github.com/LGUG-jp/netarium/issues/124) refactor: アイコン資産を用途別ディレクトリへ整理し参照方法を統一する
- [#156](https://github.com/LGUG-jp/netarium/issues/156) design: 認証・初期セットアップ・アカウント関連画面のUIを整理する
