# coupling-lens — Design Doc

- Status: Draft / P0 starter
- Date: 2026-12-07
- Scope: Local-first, language-independent refactoring candidate detection
- Name: provisional; package/repository name availability not checked

## 1. 背景と問題

既存コードベースでは cccc、hotcarpet、PhpMetrics などによって複雑性、変更頻度、結合度を観測できる。しかし複雑な関数を短くしても、設計上の意思決定が分散していれば、将来の仕様変更の負担は下がらない。特に Laravel のようなフレームワークでは、Web、CLI、Job が同じ業務処理を別々に組み立てていても、静的なクラス依存だけではそれを発見できないことがある。

本プロジェクトは、既存ツールが収集した事実を統合し、同じ責務を持つ可能性のある処理群を発見し、レビュー可能なリファクタリング候補に変換する。設計の正解を自動決定するのではなく、人間が読むべきコードを絞り込む。

## 2. 仮説

複数のエントリーポイントが同じリソースを操作し、類似した呼び出し構造を持つ場合、その背後に共通のユースケースや不変条件が存在する可能性がある。さらに同時変更履歴があれば、将来の変更コストを示す補助的な証拠になる。

本書でいう Behavioral Coupling はこのプロジェクト内の作業用語であり、既存研究における behavioral code analysis 等と同義であるとは主張しない。機能的等価性の証明も目的としない。

### 2.1 実在の TypeScript コードベースでの初期観測

ある実在の TypeScript 製 Web アプリケーションのコードベースについて、意図的に抽出した範囲で初期観測を行った（対象の名称・URL・識別子は公開版では伏せている）。

- 12ファイルを意図的に抽出した実験で、2つの API サーフェス（REST ハンドラと MCP サーバ）には共通する RPC が8件あった。共通 import による順位は3位、RPC・テーブルによる順位は1位だった。
- ある生成処理のハンドラについて、選択した10操作のソース出現順が REST と MCP の両サーフェスで完全一致した。第3のサーフェス（Web ハンドラ）と両者の LCS 類似度は0.48（15操作と10操作、共通部分列6）。
- これは既知の問題に対する再現実験であり、全数探索、AST、動的実行トレース、arcade-agent 本体による検証は未実施。選択した関数名・範囲に依存するため、未知の問題への精度の証明ではない。
- 過去の修正では、生成間隔の原子的確保を別の実行経路にも適用した事例が確認できる。

## 3. Goals / Non-goals

Goals:
- 言語非依存の証拠モデルと検出エンジンを提供する。
- PHP/Laravel を実務ターゲット、TypeScript を検証・第2アダプターとする。
- 呼び出し関係、リソースアクセス、操作列、変更結合、複雑度を統合する。
- 候補ごとに根拠、反証条件、影響範囲、改善パターン、検証計画を出す。
- 同一入力・設定・バージョンなら結果を再現できる。ネットワーク・LLM不要。

Non-goals:
- 独自の汎用 AST/型推論/コールグラフエンジン。
- ソースコードの意味的等価性、業務ルールの正しさ、実行時到達可能性の完全証明。
- DDD、Clean Architecture など特定の構造の一律強制。
- 自動修正、PR生成、本番トレース収集、外部 SaaS、テレメトリー。
- 全ての設計問題を一つのスコアに還元すること。

## 4. Architecture

```mermaid
flowchart TD
  A[Existing analyzers] --> B[Import adapters]
  C[Local runtime trace] --> B
  D[Git history] --> B
  B --> E[Normalized evidence dataset]
  E --> F[Candidate generation]
  F --> G[Evidence scoring / graph analysis]
  G --> H[Pattern classification]
  H --> I[JSON + Markdown report]
  I --> J[Human review / refactor]
  J --> K[PHPStan / Deptrac guardrails]
```

Core は Python 3.11+ を暫定採用。初期は標準ライブラリ、必要になった時だけ NetworkX を導入する。各アダプターは分析結果を NDJSON または JSON に変換し、コアに言語固有知識を持ち込まない。PHP の解析は PHPStan/Larastan の実行環境、TS は TypeScript Compiler API に委譲する。CLI はデフォルトで既存ファイルを読み込むのみ。外部コマンドを実行する収集モードは別コマンドとし、明示的な指定を要求する。

### 4.1 既存ツールの再利用方針

| Signal | Source | Phase | 備考 |
|---|---|---|---|
| Call graph (PHP) | ineersa/call-graph + PHPStan/Larastan | P1 | JSON formatter の実データで互換性・未解決率を検証 |
| Call graph (TS) | TypeScript Compiler API / ts-morph | P1 | getResolvedSignature、route callback のシンボル抽出 |
| Structural dependencies | PhpMetrics, Deptrac, TS import | P2 | クラス依存とメソッド呼び出しは別エッジ |
| Complexity | cccc, PhpMetrics | P2 | 数値と計測対象の粒度を保持 |
| Hotspot | hotcarpet / Git | P2 | 変更頻度は影響度に利用 |
| Co-change | Code Maat CSV / local Git log | P2 | コミット数・母数を保持 |
| Runtime calls | Xdebug trace | P3 | opt-in、引数等が出力されるため安全性検証必須 |
| DB resources | AST + Laravel DB::listen | P1/P3 | 静的リテラルを先に、テスト時の実測で補完 |
| Graph algorithms | NetworkX | P2 | SCC、近傍探索、クラスタリングは補助 |
| Enforcement | PHPStan, Deptrac, phpstan-functional | P3 | 人が採用した設計に対する事後の制約 |

公式仕様は参照リンクを確認済みだが、実行互換性は P0/P1 の検証対象とする。特に call-graph の出力キー、並列実行、PHPStan 設定の合成、Larastan の型解決、匿名関数の扱いを fixture で確認する。arcade-agent は任意の比較対象であり必須依存にしない。

## 5. Evidence model

### 5.1 Entity identity

分析単位はファイルではなく callable（関数、メソッド、route handler、CLI handler、job handler）。ファイルは表示・Git履歴との join に利用する。

- symbol ID: language + repo-relative path + qualified symbol + signature（オーバーロードがある場合）。匿名関数は enclosing symbol + route/handler key + AST 上の位置で識別。
- location: path, start_line, end_line。ID と表示位置を分離。匿名関数 ID はスナップショット間で安定しないことがあるため履歴対応を推測しない。
- resource ID: `db:<connection>:<schema>:<table>[:<column>]`、`rpc:<namespace>:<name>`、`external:<service>:<operation>` など。connection/schema が不明なら unknown と明記。単なる文字列一致を同一物理DBとみなさない。
- operation: read / write / delete / call / unknown。RPC 名だけで読み書きを推定しない。テーブルとカラムの粒度は別に保持する。

### 5.2 Graph

| Edge | Direction | Semantics |
|---|---|---|
| CALLS | caller → callee | 解決済み・候補・未解決を区別 |
| IMPORTS | module → module | call と混同しない |
| ACCESSES | callable → resource | access kind と evidence location |
| CO_CHANGES | file ↔ file | count, marginals, time window |
| CONTAINS | file → callable | 粒度の対応 |
| OBSERVED_NEXT | event → event | 同じ実行 trace 内の順序のみ |

各エッジに collector 名、version、snapshot、source location、resolution status、静的/動的の別を持たせる。Graph は複数の証拠を保持できる形で、最初は JSON/NDJSON と辞書、必要なら NetworkX MultiDiGraph。全体グラフを無理に一つの重みへ投影しない。

### 5.3 P0 input contract

同梱のスターターは以下の縮小スキーマだけを扱う。v1 の正式グラフスキーマは P1 で固定する。

```json
{
  "schema_version": 1,
  "snapshot": "git-reference",
  "units": [
    {
      "id": "php:app/OrderService.php:OrderService::cancel",
      "file": "app/OrderService.php",
      "line": 42,
      "resources": ["db:main:public:orders:status:write"],
      "operations": ["read:orders", "call:validate", "write:orders"],
      "sequence_kind": "static-lexical"
    }
  ],
  "cochanges": [{"a":"app/A.php","b":"app/B.php","both":6,"count_a":10,"count_b":12}]
}
```

`resources` / `operations` が欠落する場合は未観測、空配列は当該 collector の観測範囲で0件。観測範囲が同一とは限らない。cochanges の欠落は0ではなく未知。P0 は同一 sequence_kind 同士のみ比較し、静的出現順は実行順序と呼ばない。

## 6. Detection algorithm

### 6.1 Candidate generation

全 callable の組み合わせを総当たりしない。resource の逆引きインデックス、共通する callee/token の逆引き、同時変更の強い file pair を利用する。P0 はリソースまたは操作トークンを1件以上共有するペアのみ。巨大な fan-out を持つ共通トークン（logging、framework、generic CRUD など）は P1 で frequency cap / stoplist を設ける。除外した数・理由を report に明示し、取りこぼしを可視化する。

同じファイル内も候補にできる。caller→callee の直接関係にあるペアは正常な委譲の可能性があるので P1 で別分類または減点する。候補生成では DB read の共有のみを排除しないが、優先度は write や具体的な操作列を伴うものを高くする。

### 6.2 Resource similarity

集合 A, B の重み付き Jaccard:

`R(A,B) = sum(w(t), t in A∩B) / sum(w(t), t in A∪B)`

`w(t) = 1 + ln((N+1)/(df(t)+1))`。

N はリソース観測済み callable 数、df はそのリソースの出現数。全てのリソースを同一名前空間で正規化してから計算する。将来は write/read、column/table の重みを明示的に設定可能にする。両方空または欠落ならスコアなし。共通なしで片方以上非空なら0。

### 6.3 Behavioral similarity

最長共通部分列を LCS とし `B(A,B)=2*LCS_length/(len(A)+len(B))`。出現順序を維持した比較で、追加操作を許容する。短い系列の偶然一致を抑えるため、既定で共通3操作以上を要求する。静的抽出は分岐・ループ・入れ子を平坦化するため、順序はあくまで lexical order。実行トレースは別モードで同種の trace 同士を比較する。

P1 で AST の evaluation order、CFG の branch summary、深さ制限付き call expansion を検討する。複数の候補先、再帰、非同期並列、例外パスは不確実性として保持する。完全な path enumeration は行わない。wrapper を展開しても元の証拠位置を失わない。最大系列長を設け、超過は打ち切りではなく比較スキップまたは明示的な近似とする。

### 6.4 Evolutionary coupling

`E = both/(count_a + count_b - both)`。最低共変更回数3、既定の期間90日を P2 の初期値とする。rename、merge/squash、巨大整形PR、生成コード、依存更新の扱いは設定・除外記録を残す。file-level の観測を callable-level に伝播する際は「ファイル粒度」と明記。同一ファイルのペアは同時変更による独立した裏付けを持たない。

### 6.5 Ranking

P0 の affinity = 観測済みの R, B, E の加重平均（初期重み R=.35, B=.50, E=.15）。未観測の特徴は再正規化するが、スコアと evidence coverage を別に表示する。閾値は仮説。ランキングの先頭に来たことを設計負債の証明とはしない。既定では R または B による独立した候補条件を満たすこと。変更頻度・複雑度は affinity ではなく impact（改善の優先度）として P2 で分離表示する。

P0 pattern: `extract-use-case-candidate`（B>=.75、共通操作>=3、R>=.30）、`similar-operation-sequence`（B 条件のみ）、`shared-resource-review`（共通リソース>=2、R>=.30）。その他は除外。順位は score 降順、次に安定 ID。E 単独で問題と判定しない。

P1/P2 patterns:

| Evidence | Hypothesis | Refactoring candidate | Counter-evidence |
|---|---|---|---|
| 別の entry point + 共通操作列 + resource overlap | Orchestration の重複 | Extract Use Case | 権限、整合性、業務仕様が異なる |
| 同じ column への write + co-change + 異なる writer | 更新責務の分散 | Consolidate Write Ownership | 独立した業務操作が同じ状態を更新するのは正当 |
| 高複雑度 + 複数の独立した callee/resource cluster | 責務過多 | Extract Policy / split by use case | 順序やトランザクションの強い制約 |
| 複数の公開入口 + 共通 projection / guard | 不変条件の分散 | Safe Output Boundary | 公開契約や認可ポリシーが異なる |
| 循環依存 + 強い co-change | 境界の不安定さ | Introduce Seam | 正当な再帰・同一概念の内包 |

パターンはバージョン管理し、検出根拠と反証を固定テンプレートから生成する。ドメインの意味、命名、移行の正しさは人間のレビューを必要とする。

## 7. Report contract

JSON は machine-readable な source of truth、Markdown はレビュー用。候補 ID、snapshot、paths/line ranges、features（値/未知/根拠）、共有操作、操作順序の一致部分、co-changeの母数、coverage、検出パターン、反証条件、推奨される小さな検証ステップを出す。P1 で元の各 callsite へのリンクとグラフ近傍を出す。汎用の改善提案は断定しない。Markdown/JSON はローカルの機密成果物として扱う。

例: REST endpoint × MCP endpoint（以前の観測）
- Observed: 選択された静的操作列10件が一致。RPCは共通、エラー形式や認証コンテキストは異なる可能性。
- Hypothesis: 生成ユースケースの組み立てが分散。
- Suggested: 既存契約テストを確認 → 共通オーケストレーション抽出 → 片方ずつ移行 → DB権限とAPI契約を維持 → 再分析。
- Reject if: 意図的な契約差が大きく、共通化で分岐や権限が増える。
- Expected measurement: オーケストレーションの所有箇所 2→1。単純なスコア低下を成功としない。

## 8. CLI / repository layout

初期 CLI（スターター実装済み）:

```sh
python coupling_lens.py fixtures/example-replay.json --output report.json --markdown report.md
python -m unittest discover -s tests -v
```

将来 CLI（未実装）:

```sh
coupling-lens collect --adapter phpstan-callgraph --input calls.json --out evidence/
coupling-lens collect --adapter typescript --project tsconfig.json --out evidence/
coupling-lens collect --adapter code-maat --input coupling.csv --out evidence/
coupling-lens analyze --evidence evidence/ --config coupling-lens.toml --out report/
coupling-lens compare --before before.json --after after.json
```

目標レイアウト: `core/`, `adapters/{php,typescript,git,metrics}/`, `patterns/`, `fixtures/`, `tests/`。P0 は単一 Python モジュールを維持し、責務が増えた段階で分割する。ライセンスは MIT を候補とするが、第三者ツールの再配布条件を確認するまでバンドルしない。

## 9. Security / operational constraints

- オフラインで完結。ネットワークアクセス、LLM、テレメトリー、クラウドアップロードは実装しない。
- 収集コマンドは明示的に指定された作業ディレクトリでのみ動作。既定は read-only。任意コマンドを設定から実行しない。対象コードの bootstrap や composer scripts が動く分析器は信頼されたローカル環境でのみ使用。
- SQL は操作種別・table/column・callsite のみ。bind values、raw SQL、実データ、認証情報、URL query、環境変数値、関数引数・戻り値を保存しない。安全に解析不能なら unknown とする。
- DB::listen はテスト環境 opt-in。本番 DB に接続しない。SQL の識別子自体も機密になり得る。Git の author/subject/body を分析結果に保存しない。
- Xdebug trace は引数・値を含み得るため、安全な収集設定・隔離・削除手順を実証するまで実装しない。
- ローカル出力に絶対パスを含めない。成果物を `.gitignore` し、外部共有用 redaction は別機能。匿名化しても社内規定に従う。
- データセットに不正な ID・重複 ID・不正な counts があれば失敗。途中欠損は検出し、完全な解析と誤表示しない。

## 10. Evaluation plan

### P0: 再現性の確認

- 同梱の fixture（以前の抽出結果3件を転記し、公開用に匿名化したもの）で REST×MCP の B=1.0、Web×REST の B=.48 を確認。
- 制御 fixture で同じリソースでも操作順序が逆の例、共通処理への単純委譲、短い一致、欠落、並び替えを検証する。
- この fixture は既知の問題に合わせて選んだもの。スコアが高くなることを精度の証明にしない。

### P1: 未知の問題の発見（主たる Go/No-go）

- 対象コードベースの snapshot を実際に clone し、TS Compiler API で全本番 callable を収集。特定の機能を指定せずに候補生成する。
- 同一 snapshot の jscpd / cccc / import-only / resource-only / combined を比較。現行ツールの出力をまず再利用する。
- PHP の人工 fixture + 1つの公開 Laravel アプリで call-graph/Larastan の実際の出力を読み込む。DI、Facade、Eloquent、静的・動的・匿名呼び出しを含める。型解決率と未解決率を報告。
- 上位20候補を人が blind review（根拠となるコードと過去の変更を確認し、スコアを伏せて採用可否を付ける）。候補外20件もランダムに確認し、見落としの手掛かりとする。
- 既知の重複ユースケースの再発見に加え、未知の採用可能な候補3件以上、Precision@20 >= 0.5 を仮の Go 条件とする。全数の正解集合がないため recall を断定しない。小標本の限界も明示。
- 通常のレビューや jscpd と比較して追加価値がない場合は設計を見直す。閾値を同一 fixture に過適合させない。

### P2: 優先順位と改善効果

- Co-change、hotspot、complexity を追加し、順位の変化と誤検出の種類を記録。
- 実際に採用された1〜2件の修正前後で、変更すべき所有箇所、テスト独立性、次の仕様変更で触る箇所が減ったかを測る。過去のPRを再演する場合は未来情報リークを避ける。
- 目標性能（仮）: 10,000 callable / 100,000 edge の正規化済み入力で 60秒以下、1GB以下。収集器の実行時間は別計測。候補爆発・長大LCS を防ぐ制限を計測する。

## 11. Implementation phases / acceptance

| Phase | Deliverables | Exit criteria |
|---|---|---|
| P0 | normalized input, candidate rank, LCS, JSON/MD, fixture tests | 固定fixtureで再現、未知/空区別、オフライン |
| P1a | TS collector, route/callable identity, source evidence | 対象コードベースの全数分析、既知/未知候補のレビュー |
| P1b | PHP call-graph importer, PHP resource collector | 公開Laravelで型解決とリソース精度確認 |
| P2 | Code Maat / metrics adapters, graph analysis, impact ranking | ablation と実修正前後比較 |
| P3 | optional test traces, config/patterns, enforcement guidance | 安全なローカル実行と実務試用 |

P0 starter は入力済み evidence のみを分析する。自動収集・本物のコールグラフ・実行時トレース・全数解析・性能目標の検証は未実装。P1 で初めて業務適用可能性を評価する。初期成果が弱ければ P2 に進まない。

## 12. Initial instructions for Claude Code / Codex

1. 同梱の P0 を実行し、出力とテストを確認する。Design Doc を仕様の起点とする。
2. P1a と P1b を独立した小さな変更に分ける。最初は TypeScript Compiler API で全数収集し、対象コードベースを blind にランキングする。特定機能に固有の関数名をルールにハードコードしない。
3. `ineersa/call-graph` の実際の formatter 出力を検証し、最小の adapter を実装する。既存の call graph が十分なら自作しない。resource extraction のみ言語固有実装を許容する。
4. レポートに事実と仮説を分離し、未解決・欠落・粒度を明示する。既存仕様に反する統合はしない。
5. 実験結果、採用/不採用の理由、再現コマンドを ADR/experiment report に残す。
6. Go/No-go を評価するまでクラスタリング、UI、サーバー、自動修正を先行実装しない。

## 13. References

- PHPStan call graph: https://github.com/ineersa/call-graph ; https://packagist.org/packages/ineersa/call-graph
- Code Maat: https://github.com/adamtornhill/code-maat
- TypeScript Compiler API: https://github.com/microsoft/TypeScript/wiki/Using-the-Compiler-API
- ts-morph type checker: https://ts-morph.com/navigation/type-checker
- Laravel DB listener: https://laravel.com/docs/12.x/database#listening-for-query-events
- NetworkX: https://networkx.org/documentation/stable/reference/algorithms/community.html
- Deptrac: https://github.com/deptrac/deptrac
- PhpMetrics: https://github.com/phpmetrics/PhpMetrics
- cccc: https://github.com/moznion/cccc
