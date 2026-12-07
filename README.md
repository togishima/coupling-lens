# coupling-lens

複数のエントリーポイントが同じリソースを操作し、類似した呼び出し構造を持つ箇所を「振る舞いの結合（Behavioral Coupling）」として検出し、レビュー可能なリファクタリング候補に変換する、ローカル完結型の分析ツール。

複雑な関数を短くしても、設計上の意思決定が分散していれば将来の仕様変更の負担は下がらない。coupling-lens は既存ツールが収集した事実（呼び出し関係、リソースアクセス、操作列、変更結合、複雑度）を統合し、人間が読むべきコードを絞り込む。設計の正解を自動決定するものではない。

設計の詳細は [DESIGN.md](DESIGN.md)、TypeScript コードベースでの評価結果は [EVALUATION.md](EVALUATION.md)、PHP/Laravel コードベースでの評価結果は [EVALUATION-P1B.md](EVALUATION-P1B.md) を参照。

## 特徴

- 言語非依存の証拠モデルと検出エンジン（コアは Python、標準ライブラリのみ）
- 候補ごとに根拠（共有リソース・一致した操作列）と反証条件を提示
- 観測されていない信号と「0件」を区別し、スコアと evidence coverage を分けて表示
- 完全オフライン動作。ネットワーク・LLM・テレメトリーなし。同一入力では結果を再現可能
- 対象コードベース固有の関数名や既知の問題をルールにハードコードしない

## レイアウト

```
coupling_lens.py          検出コア（正規化済み evidence の読み込み・候補生成・ランキング）
fixtures/                 再現用 fixture（実在コードベースからの抽出を匿名化したもの）
tests/                    コアのユニットテスト
adapters/typescript/      TypeScript 証拠コレクタ（ts-morph）
adapters/php/             PHP 証拠コレクタ（PHPStan + ineersa/call-graph のインポーター、nikic/php-parser 製リソース収集、統合スクリプト、検証用 fixture）
DESIGN.md                 設計文書
EVALUATION.md             P1a 評価サマリー（匿名化済み）
EVALUATION-P1B.md         P1b 評価サマリー（公開 Laravel アプリでの計測）
```

## 使い方（コア）

Python 3.11+ が必要。

```sh
# fixture に対する再現実行
python coupling_lens.py fixtures/example-replay.json --output report.json --markdown report.md

# テスト
python -m unittest discover -s tests -v
```

入力は Design Doc §5.3 の縮小スキーマ（`schema_version: 1`）に従う JSON。ユニット（callable）ごとにリソースと操作列を与えると、候補ペアを JSON + Markdown で返す。

## TypeScript アダプター

`adapters/typescript/adapter.mjs` は ts-morph（TypeScript Compiler API）で対象プロジェクトの本番 callable を走査し、コアが読める evidence JSON を生成するコレクタ。

- 関数・メソッド・変数束縛された関数式・ルートハンドラ等の匿名関数をユニットとして収集
- リソースアクセス（RPC 呼び出し、DB テーブルへの CRUD チェーン、外部ホストへの fetch）と、字句順の操作列を抽出
- 呼び出しは型チェッカーで解決を試み、解決可否を別データ（evidence-extended）に保持
- 対象コードの固有名は一切ハードコードしていない。読み取り専用・オフラインで動作する

```sh
cd adapters/typescript
npm install
node adapter.mjs /path/to/target-project   # evidence.json / evidence-extended.json を生成
```

## PHP アダプター

`adapters/php/collect_resources.php` は nikic/php-parser で Laravel 系コードベースの callable（メソッド・関数・クロージャ）を走査し、コアが読める evidence JSON を生成するコレクタ。構文だけを見るので、対象アプリの `composer install` は要らない。

- Eloquent モデル・`DB` ファサード・生 SQL からテーブルを、`Cache`・`Http`・`Storage` ファサードからキャッシュキーと外部ホストをリソースとして抽出
- `vendor`・`tests`・`node_modules`・`.git` は常に除外。シーダーなど候補から外したいディレクトリは `--exclude <ディレクトリ名>` で足す（繰り返し指定可）
- PHPStan + ineersa/call-graph の呼び出しグラフを使う場合は `import_callgraph.py` と `merge_evidence.py` で統合する（形式は [adapters/php/CALLGRAPH-FORMAT.md](adapters/php/CALLGRAPH-FORMAT.md)）

PHP 8.2+ と Composer が必要。

```sh
cd adapters/php
composer install --no-dev
php collect_resources.php /path/to/target-project --snapshot <label> --output evidence.json \
    [--report report.json] [--exclude seeders]
cd ../..
python coupling_lens.py adapters/php/evidence.json --output report.json --markdown report.md \
    --df-cap-frac 0.1 --df-cap-min 50 --gate-extract --demote-local
```

## ステータス

- P0（正規化入力・候補ランキング・fixture テスト）: 実装済み
- P1a（TypeScript コレクタ＋実在コードベースでの全数評価）: 評価完了。Precision@20 は改善ラウンドで 0.45 → 0.60、P1b へ進行可と判定（詳細は EVALUATION.md）
- P1b（PHP アダプター）: 実装済み。公開 Laravel アプリでの計測結果は EVALUATION-P1B.md（Go/No-go の判定は記載していない）

## ライセンス

MIT License（[LICENSE](LICENSE) 参照）
