**位置づけ**: 仕様文書（アーキテクチャ設計書）
**対象読者**: 開発者
**上位文書**: requirements.md（全体）
**詳細**: 詳細は doc-index.md を参照

---

# アーキテクチャ設計書: トレーニング記録管理システム

## 1. システム全体像

### 1-1. 構成図

```mermaid
flowchart TD
    Trainer[トレーナー（内部）]
    Client[クライアント（外部）]

    subgraph Sakura["さくらのクラウド IaaS（trs01-prod / Ubuntu 24.04）"]
        subgraph AppServer["アプリケーションサーバー"]
            Nginx["nginx 1.24<br/>trainer: miraidogwellness-trs01-staff.inmylife1965.com<br/>client: miraidogwellness.inmylife1965.com"]
            App[PHP 8.4-FPM + Laravel 12.x]
        end
        Cron[cron]
        DB[(MySQL 8.0)]
        LocalAudio[音声ファイル<br/>ローカル storage/app/]
    end

    subgraph SakuraObj["さくらのオブジェクトストレージ（S3互換）"]
        Media[メディア（写真・動画）<br/>trs01-media-prod]
    end

    subgraph External["外部サービス"]
        OpenAI[OpenAI API<br/>Whisper（文字起こし）・愛犬性格診断の自動生成]
        Anthropic[Anthropic API<br/>Claude（要約・愛犬性格診断の自動生成）]
        Gemini[Google Gemini API<br/>愛犬性格診断の自動生成（2026-10-20 追加）]
        R2[Cloudflare R2<br/>バックアップ保管]
        SMTP[さくら SMTP<br/>メール送信]
    end

    Trainer -->|HTTPS / certbot| Nginx
    Client -->|HTTPS / certbot| Nginx
    Nginx --> App
    Cron --> App
    App --> DB
    App --> LocalAudio

    App -->|署名付きURL| Media
    App --> OpenAI
    App --> Anthropic
    App --> Gemini
    App --> R2
    App --> SMTP
```

※ トレーナー（内部）と会員（外部）は別々のサブドメインから同一の Laravel アプリケーションに接続する。nginx が 2 つのサーバー名を受け、アプリ側でサブドメイン（本番）またはパス（ローカル）により経路を分ける。詳細は「2-4. インフラ・ミドルウェア」のサブドメイン構成を参照。

### 1-2. 構成の説明

本システムは、Webブラウザから利用するシステムである。
サーバー側の処理はさくらのクラウド IaaS 上で動作し、メディア保管にさくらのオブジェクトストレージを、その他の連携に外部サービスを利用する。

**利用者**

- **トレーナー（一般）**：クライアント情報・トレーニング記録などの登録・閲覧を利用する（内部利用者）
- **トレーナー（管理者）**：上記に加えて、利用者管理・マスタ管理等の機能を利用する（内部利用者）
- **システム管理者**：システム開発事業者が保守・緊急対応を行う
- **クライアント（飼い主）**：自分に紐づくトレーニング記録・メディアの閲覧を中心に行う（例外としてトレーニーの写真〔会員写真〕の登録・削除と、愛犬の基本情報〔名前・犬種・性別・誕生日・去勢・避妊〕の変更〔S-1417。2026-10-18 追加〕だけは行える。外部利用者。初回設定が完了したクライアントのみ）。愛犬アンケート（S-1413）はログインせずに愛犬アンケート用 URL から答えるもので、クライアントの権限には含めない（requirements.md 5-1）

**利用環境**

- **PC**：Windows + Google Chrome
- **タブレット**：iPad + Google Chrome
- ※ 上記以外の環境（macOS、Linux、Chrome 以外のブラウザ、iPad 以外のタブレット、スマートフォン等）は動作保証対象外
- ※ クライアント（外部利用者）は自宅・スマートフォン等、機関の許可 IP 外からも閲覧する

**通信・サブドメイン**

- HTTPS による暗号化通信（Let's Encrypt を certbot で取得・自動更新）
- トレーナー（内部）とクライアント（外部）は別々のサブドメインから接続する
  - トレーナー用：`miraidogwellness-trs01-staff.inmylife1965.com`
  - クライアント用：`miraidogwellness.inmylife1965.com`
- 両サブドメインは同一の Laravel アプリケーションに接続し、アプリ側でサブドメイン（本番）またはパス（ローカル）により経路・セッション・IP 制限を分ける（詳細は 2-4 参照）

**アプリケーションサーバー（さくらのクラウド IaaS）**

- **サーバー**：trs01-prod（Ubuntu 24.04）
- **Webサーバー**：nginx 1.24
- **アプリケーション実行**：PHP 8.4-FPM + Laravel 12.x

**データベース（同一サーバー上）**

- MySQL 8.0

**ファイル保管**

- **音声ファイル**：サーバーローカルの storage/app/ 配下（文字起こし・要約のための中間生成物として、外部 API 送信を含めサーバーローカルで完結）
- **メディア（写真・動画）**：さくらのオブジェクトストレージ（S3 互換、`trs01-media-prod`）。クライアントへは署名付き URL で配信する
- **バックアップファイル**：Cloudflare R2（league/flysystem-aws-s3-v3 経由）

**外部サービス**

- **OpenAI API**：音声ファイルの文字起こしに使用（Whisper）。愛犬性格診断のアドバイスとスタッフ用メモの自動生成（S-0313 の［AIで自動生成（OpenAI）］）にも使用（**2026-10-20 追加**。下の「外部の AI に送るデータ」）
- **Anthropic API**：文字起こしの要約に使用（Claude）。愛犬性格診断のアドバイスとスタッフ用メモの自動生成（S-0313 の［AIで自動生成］。2026-10-19 変更：その前の呼び名は［AIで下書き］）にも使用（**2026-10-19 追加**。2026-10-20 から［AIで自動生成（Claude）］。下の「外部の AI に送るデータ」）
- **Google Gemini API**：愛犬性格診断のアドバイスとスタッフ用メモの自動生成（S-0313 の［AIで自動生成（Gemini）］）に使用（**2026-10-20 追加**：2026-10-20 のユーザーレビューで、しばらく 3 社を比べながら使い、最終的に 1 つに絞るため。下の「外部の AI に送るデータ」）
- **メール送信**：さくらのレンタルサーバー SMTP（招待メール等の送信）

**運用**

- **定期バッチ**（バックアップ・音声ファイルの削除・アカウントのロック）：Laravel のスケジュールで自動実行。cron は `schedule:run` を毎分動かす 1 行だけ（**2026-10 変更**。時刻はバッチ設計書 1-1）
- **メンテナンス**：SSH 接続によるコマンド実行（バックアップ手動実行・リストア等）

---

## 2. 技術スタック

### 2-1. フロントエンド

| 項目 | 技術 | 説明（選定理由など） |
|------|------|---------|
| テンプレートエンジン | Blade（Laravel標準） | Laravelと統合されており、追加設定なしで使える。サーバーサイドで画面を生成するため、SEOや初期表示速度の心配がない |
| CSSフレームワーク | Bootstrap 5.3.8（npm、ビルドに含める。**バージョンを完全固定**） | 業務アプリケーションに適したUIコンポーネントが豊富。レスポンシブ対応済み。トレーナー側の共通レイアウトは `resources/sass/app.scss` から `@import 'bootstrap/scss/bootstrap'` で取り込み、`resources/js/bootstrap.js` が `import * as bootstrap from 'bootstrap'` で `window.bootstrap` に載せる。録音実行の画面（`recording-v2/session.blade.php`、`layouts.app` を使わない独立 HTML）は共通の `app.scss`・`app.js` を載せると見た目が変わるため、専用の入口 `resources/js/recording-session.js` から素の Bootstrap の CSS・JS を読み込む。**外部 CDN からは読み込まない**（面談中にネット接続が不安定でも、録音のあとのモーダルが動くようにするため） |
| CSSプリプロセッサ | sass 1.98.0 | Bootstrap の SCSS ソースをコンパイルするために使用 |
| CSS依存ライブラリ | @popperjs/core 2.11.8 | Bootstrapのドロップダウン等で必要 |
| オートコンプリート | Select2 4.1.0-rc.0 + select2-bootstrap-5-theme 1.3.0 + jQuery 3.7.1（npm、ビルドに含める。**いずれもバージョンを完全固定**） | 会員・登録者の選択欄の検索・候補表示に使用（録音準備・音声アップロード・文字起こしテキスト・メディア一覧）。Bootstrap 5 テーマで見た目を統一。jQuery は Select2 の依存としてだけ使い、ほかの用途では使わない。入口は `resources/js/select2.js` に集約し、`window.$`・`window.jQuery` に jQuery を載せ、Select2 を jQuery に組み込み、Select2 の CSS とテーマの CSS もこの入口から取り込む。使う画面でだけ `@vite(['resources/js/select2.js'])` して読み込む（共通の `app.js` には載せない）。**外部 CDN からは読み込まない** |
| ドラッグ&ドロップ並べ替え | sortablejs 1.15.7（npm、ビルドに含める。**バージョンを完全固定**） | トレーニング記録の登録・編集画面のメディアセクションの並べ替えに使用。入口 `resources/js/sortable.js` で `import Sortable from 'sortablejs'` し `window.Sortable` に載せる。使う画面でだけ `@vite(['resources/js/sortable.js'])` して読み込む（共通の `app.js` には載せない）。**外部 CDN からは読み込まない** |
| アイコン・UIライブラリ | 該当なし（Bootstrap標準のみ） | 専用アイコンライブラリは未導入。必要に応じて将来導入を検討 |
| QR コード生成 | qrcode 1.5.4（npm、ビルドに含める） | メールアドレス登録用 URL の QR コード表示（S-0307。2026-10-18 から印刷はせず、その場で読み取ってもらう）と、愛犬アンケート用 URL の QR コード表示（S-0311 愛犬アンケートの案内画面。**2026-10 追加**）、愛犬性格診断用 URL の QR コード表示（S-0312 愛犬性格診断の案内画面。**2026-10 追加**）で使用。**外部 CDN からは読み込まない**（面談中にネット接続が不安定でも QR を表示できるようにするため） |
| グラフ描画 | Chart.js 4.5.1（npm、ビルドに含める） | 会員ダッシュボード（S-1402）のトレーニー体重推移グラフで使用。トレーニー詳細（S-0309）の愛犬性格診断のレーダーチャートでも使う（**2026-10 追加**。新しいパッケージは足さず、読み込む部品に `RadarController`・`RadialLinearScale` などを足す）。**外部 CDN からは読み込まない**（qrcode と同じ方針。既存プロジェクトが npm 統一のためそれに合わせる）。バンドルサイズ抑制のため必要なコンポーネントだけを `Chart.register()` で登録するツリーシェイク前提の import 形式を採る |
| 日付選択 | flatpickr 4.6.13（npm、ビルドに含める） | トレーナー側のフォーム・検索・計測値モーダルの `.datepicker` 入力欄で使用。**外部 CDN からは読み込まない**（qrcode・Chart.js と同じ方針）。**バージョンは `package.json` で完全固定**（範囲指定の `^` を使わない）。`resources/js/app.js` で `import` し、`localize(Japanese)` で日本語化。CSS は `resources/sass/app.scss` から `@import 'flatpickr/dist/flatpickr.css'` で読み込む。インラインの script 側は `window.flatpickr` で参照する（会員側のログイン前のレイアウトでは使わず、`<input type="date">` を使う）。**2026-10 変更**：トレーニーの誕生日（S-0308・S-0310）は年・月・日の 3 つの数字欄（`type="text" inputmode="numeric"`）に変わり、flatpickr を使わなくなった（requirements.md 6-16「年齢の表示規則」）。会員側のマイページ登録（S-1403）からも愛犬の誕生日の `<input type="date">` がなくなり、愛犬アンケート（S-1413）の誕生日もトレーナー側と同じ数字欄のため、会員側で日付の入力欄を使う画面は今はない。他のトレーナー側の `.datepicker`（会員・トレーニング記録・計測値・契約・検索など）は引き続き flatpickr を使う。**2026-11 変更**：利用の登録・編集モーダル（S-0305-M05）の利用日からは flatpickr を外した（右に置いた予約状況のカレンダーと役割が重なるため。欄への直接入力はできる） |
| ビルドツール | Vite 7.0.7 + laravel-vite-plugin 2.0.0 | Laravel標準のビルドツール。高速な開発サーバーとビルドを提供 |

### 2-2. バックエンド

#### 2-2-1. 基盤

| 項目 | 技術 | 説明（選定理由など） |
|------|------|---------|
| フレームワーク | Laravel 12.x | PHPの主要フレームワーク。認証、バリデーション、ORM、マイグレーションなど必要な機能がすべて組み込まれている |
| 言語 | PHP 8.4（FPM） | Laravel 12.x の対応バージョン。さくらのクラウド IaaS 上で nginx + PHP-FPM 構成で動作 |
| ORM | Eloquent（Laravel標準） | テーブルとモデルの対応が直感的で、リレーション定義やクエリビルダーが強力 |

#### 2-2-2. ファイルストレージ

保管対象の性質に応じて、ローカルとオブジェクトストレージを使い分ける。

| 項目 | 技術 | 説明（選定理由など） |
|------|------|---------|
| 音声ファイル | local（サーバーローカル） | storage/app/ 配下に保存。音声録音はブラウザ MediaRecorder API でクライアント側で録音後、サーバーへ送信。文字起こし・要約のための中間生成物であり、外部 API 送信を含めサーバーローカルで完結する |
| メディア（写真・動画） | S3 互換オブジェクトストレージ（`media` ディスク、現構成はさくらのオブジェクトストレージ） | バケット `trs01-media-prod`（エンドポイント s3.tky01.sakurastorage.jp、jp-east-1、use_path_style_endpoint=true）。league/flysystem-aws-s3-v3 経由。接続情報は `.env` の `MEDIA_STORAGE_*` で管理し、プロバイダ差し替え時は値の書き換えのみで対応可能。クライアントへの配信・トレーナーの直アップロードは署名付き URL で行う（バケット CORS の AllowedOrigins にトレーナー用サブドメインを許可）|
| トレーニー写真 | S3 互換オブジェクトストレージ（`media` ディスクを共用） | 同じバケット `trs01-media-prod` に**キーの名前空間だけ分けて**保存する（`trainees/YYYYMM/{uuid}.jpg` 固定、詳細は db-schema.md D-0700 注記参照）。ディスク・バケット・接続情報は上のメディアと完全に共通（別バケットは作らない — 運用対象を増やさないため）。**アップロードはサーバ経由**（会員がダッシュボードから multipart POST → サーバ側で長辺 400px にリサイズ・JPEG 変換 → ストレージに保存）。**署名付き URL の直アップロードは使わない**（写真 1 枚のためだけに CORS 設定・実装の複雑さを増やさない。詳細は screen-design.md S-1402「検討して採らなかった案」#2 参照）。**配信は署名付き URL**（既存メディアと同じく `Storage::disk('media')->temporaryUrl()` で発行）|
| トレーナー用写真 | S3 互換オブジェクトストレージ（`media` ディスクを共用） | **2026-11 追加**（requirements.md 6-16-20）。同じバケットに、会員写真とは**別のキーの頭**（`trainee-trainer-photos/YYYYMM/{uuid}.jpg` 固定。db-schema.md D-0700 注記参照）で保存する。トレーナーがメディア一覧から選んだ写真の表示用の画像を、サーバー側で長辺 400px の JPEG にして保存する（コピー。ブラウザからのアップロードはない）。**配信は署名付き URL**（トレーナー側の画面だけ。会員側には出さない）|

#### 2-2-3. 外部API実行

| 項目 | 技術 | 説明（選定理由など） |
|------|------|---------|
| 文字起こし | openai-php/client 0.19.0 + openai-php/laravel 0.19.0（Whisper API） | OpenAI APIクライアントとLaravel統合パッケージ |
| 文字起こし前処理 | FFmpeg（`config('media.ffmpeg_path')`） | Whisper API の 1 リクエスト上限（25MB）に収めるため、24MB を超える音声ファイルはサーバー側で送信前にダウンコンバートする（モノラル・16kHz・Opus 24 kbps 固定の Ogg）。元の録音ファイルは変更・削除しない |
| 要約 | anthropic-ai/sdk 0.6.0（Claude API） | Claude APIクライアント |
| 実行方式 | キュー（本番は database ＋ supervisor で常駐させたワーカー 2 つ。開発はふだん sync）（**2026-10 変更**） | **2026-10 変更**：文字起こし・要約・トレーニング記録の自動作成（TranscribeAudioJob・SummarizeJob・CreateTrainingRecordFromAudioJob）と、メディアの変換・サムネイル（ConvertMediaJob・GenerateThumbnailJob）を、キューで後ろで動かす。キューの接続（`QUEUE_CONNECTION`）は、本番は `database`、開発はふだん `sync`（その場で動く）。並び（キュー）は音声 `audio`・メディア `media` に分け、本番はワーカーを 2 つ（`--queue=audio` と `--queue=media,default`）にする（数分かかる文字起こしの間も、サムネイルを待たせないため。アプリ構築手順書 第10段階）。画面は状態を返す API（`GET /api/audio-records/{id}/status`・`GET /api/media-records/{id}/status`）を問い合わせて終わりを待つ作りで、キューでも sync でも動く。録音実行の「作成する」は、文字起こし → 要約 → トレーニング記録の作成をひとつながり（`Bus::chain`）で渡し、画面は待たずにログアウトする。どのジョブも 1 回だけ試す（`$tries = 1`）。以前（2026-09 まで）は、文字起こし・要約はブラウザで応答を待つ同期実行で、60 分程度の録音で 60 秒を超えるため、nginx でこの 2 つの API だけ `fastcgi_read_timeout` を 300 秒に延ばしていた（アプリ構築手順書 7-2。設定は sync の環境のために残している） |

### 2-3. データベース

| 項目 | 技術 | 説明（選定理由など） |
|------|------|---------|
| データベース | MySQL 8.0（InnoDB / utf8mb4） | さくらのクラウド IaaS 上の同一サーバーで稼働（本番 DB `training_record_01`）|
| セッションストア | database（DBドライバ） | Redis 等の外部ストアを使わず DB ドライバを採用。セッション有効期限はトレーナー／クライアントで別に設定する（サブドメイン分離により役割別に運用。詳細は 2-4 のサブドメイン構成、および api-design.md の認証方式を参照）|
| キャッシュストア | database（DBストア） | 外部キャッシュサーバーを使わず、DB ストアを採用 |

### 2-4. インフラ・ミドルウェア

| 項目 | 技術 | 説明（選定理由など） |
|------|------|---------|
| ホスティング | さくらのクラウド IaaS（trs01-prod） | 国内データセンター。root 権限でミドルウェアを自由に構成でき、非同期ワーカーやサブドメイン運用に対応可能 |
| OS | Ubuntu 24.04 | クラウド IaaS 上で運用。SSH 接続によるコマンド実行・保守が可能 |
| Webサーバー | nginx 1.24 + PHP 8.4-FPM | nginx がサブドメインごとに server ブロックで受け、PHP-FPM（ソケット経由）へ渡す |
| SSL | Let's Encrypt（certbot、自動更新） | HTTPS 通信を必須化。サブドメインごとに証明書を取得・自動更新 |

**サブドメイン構成（トレーナー／クライアントの境界）**

トレーナー（内部）とクライアント（外部）を、別々のサブドメインで分離する。動機は、セッションタイムアウトを役割別に設定できるようにすることと、IP 制限をトレーナー機能にだけ素直に適用できるようにすること（設計の歪みの解消）。

- **サブドメイン**
  - トレーナー用：`miraidogwellness-trs01-staff.inmylife1965.com`
  - クライアント用：`miraidogwellness.inmylife1965.com`
  - URL パスプレフィックスは全環境で維持する。本番はサブドメインで、開発環境はパス（`/client-portal/*` か否か）で経路を分ける。内部／外部の判定は、パス判定を維持したまま本番向けにホスト判定を足す。
  - サブドメインのホスト名は `config/subdomain.php`（`trainer_host` / `client_host`、env 経由）で管理し、環境ごとに切り替える。両キーが未設定の場合はホスト制約を掛けず、任意のホスト名を受ける。開発環境では両キーを未設定にし、`localhost` / `127.0.0.1` や LAN の IP アドレス等、任意のホスト名でアクセスできるようにする。
- **セッション**
  - トレーナー用とクライアント用でセッションを分離する。`SESSION_DOMAIN` を各サブドメイン限定にし、Cookie 名も役割別に別名化する（トレーナー用 `trs01-staff-session`、クライアント用 `trs01-client-session`）。
  - セッション有効期限（時間経過ログアウト）は役割別の固定値とし、ミドルウェアがリクエストのサブドメイン（またはガード）を見て、Cookie 名と有効期限をセットで動的に切り替える。
- **IP 制限**
  - IP 制限はトレーナー用サブドメインのルートにのみ適用する（クライアント用サブドメインには適用しない）。ログイン・システム管理者・ローカルホストは制限対象外。
- **メディアの CORS**
  - メディアの署名付き URL 直アップロードはトレーナー側機能のため、オブジェクトストレージ（`trs01-media-prod`）のバケット CORS の AllowedOrigins にトレーナー用サブドメインを許可する。
  - **会員側のトレーニー写真（S-1402 で会員がアップロードする写真、要件定義書 6-15-15）は、サーバ経由の multipart POST 方式のためバケット CORS 設定の変更は不要**。ブラウザから直接ストレージへ書き込む経路がなく、プリフライトが走らないため。会員用サブドメイン（`miraidogwellness.inmylife1965.com`）を AllowedOrigins に追加する必要はない（**将来、会員側でも署名付き URL 直アップロードを採用する場合は、この設定変更が必要になる**）。

### 2-5. 開発ツール

| 項目 | 技術 | 用途 |
|------|------|------|
| パッケージ管理（PHP） | Composer | PHPの依存関係管理 |
| パッケージ管理（JS） | npm | JavaScriptの依存関係管理 |
| バージョン管理 | Git | ソースコード管理 |
| リンター（PHP） | Laravel Pint 1.24 | コードスタイルの統一 |
| REPL | laravel/tinker 2.10.1 | 対話型シェル（Laravel標準同梱） |
| 並列実行 | concurrently 9.0.1 | 複数プロセスの並列起動（npm script用） |

### 2-5-1. 外部の AI に送るデータ（愛犬性格診断のアドバイスの下書き。2026-10-19 追加）

2026-10-19 のユーザーレビューで、トレーナーさんの今の仕組み（Google スプレッドシート＋GAS＋Gemini）と同じ作りで始めることにした。AI はまず Claude（今の要約で使っているもの）で試し、Gemini にするかはあとでトレーナーさんと相談して決める（要件定義書 6-16-19）。

- **送るデータ**：愛犬の名前・タイプ・点数（7 つのカテゴリ）・**その愛犬性格診断で答えた自由記述の質問（4 問）**（その診断の結果に保存した答え。**2026-10-19 変更**：その前は「愛犬アンケートの暮らしの様子の 4 問」と書いていたが、2026-10-19 の `1b8c782` から送るのはその診断の結果の 4 問で、書き方が食い違っていたため直した）。指示文（`system_settings` の `evaluation_prompt_current`）に差し込んで送る
- **送らないデータ**：会員様（飼い主様）の名前・住所・電話番号・メールアドレス、犬種・年齢・性別。組み立ては `App\Services\EvaluationDraft\PersonalityEvaluationPrompt::data()` の 1 か所で、ここに入れたものだけが送られる
- 自由記述の質問の答えには、お客様が名前・住所などを書いている恐れがある（伏せ字の処理はしない。トレーナーが下書きを読んで直す）
- **3 社の AI**（**2026-10-20 変更**：2026-10-20 のユーザーレビューで、しばらく Claude・OpenAI・Gemini の 3 社を比べながら使い、最終的に 1 つに絞るため。その前は Claude だけで、設定 `EVALUATION_DRAFT_DRIVER`〔既定 `anthropic`〕で `AppServiceProvider` が実装を選んでいた。この設定は外した）：送り先は **Anthropic（Claude）・OpenAI・Google（Gemini）**。**送るデータ・指示文・書式の決まり・返事の後始末は 3 社とも同じ**。コントローラーはインターフェイス `App\Services\EvaluationDraft\EvaluationDraftGenerator` だけを使い、S-0313 で押したボタンの `provider`（`claude`・`openai`・`gemini`）から、`App\Services\EvaluationDraft\EvaluationDraftProviders`（AI の名前 → 実装・ボタンの名前の対応表の 1 か所）が実装を選ぶ。キーかモデルの設定が空の AI は、ボタンを出さず、送られても呼ばない
  - **Claude**（`ClaudeEvaluationDraftGenerator`。今のまま）：anthropic-ai/sdk の Messages API。書式の決まりを `system`、指示文をユーザーの発言に入れる。キーは SDK がヘッダーで送る
  - **OpenAI**（`OpenAiEvaluationDraftGenerator`）：文字起こしで使っている openai-php（`OPENAI_API_KEY`）の Chat Completions。書式の決まりを `system` の発言、指示文を `user` の発言に入れる。出す長さの上限は `max_completion_tokens`。キーはクライアントが `Authorization` ヘッダーで送る。文字起こしとは別に、時間切れ 60 秒の HTTP クライアントで作る（文字起こしの `OPENAI_REQUEST_TIMEOUT` には左右されない）
  - **Gemini**（`GeminiEvaluationDraftGenerator`）：SDK は入れず、Laravel の HTTP クライアントで `POST https://generativelanguage.googleapis.com/v1beta/models/{モデル}:generateContent`。書式の決まりを `systemInstruction`、指示文を `contents`（`role: user`）に入れる。出す長さの上限は `generationConfig.maxOutputTokens`。**API キーは URL に入れず、ヘッダー `x-goog-api-key` で送る**（URL がログに残っても漏れないように）
  - 設定（`config/services.php`。`.env` から読む。キーの値はコードに書かない）：Claude は `ANTHROPIC_API_KEY`・`ANTHROPIC_MODEL`（今のまま）、OpenAI は `OPENAI_API_KEY`（文字起こしと同じ）・**`OPENAI_EVALUATION_MODEL`**（文を書くモデル。**既定の値は持たない**）、Gemini は **`GEMINI_API_KEY`**・**`GEMINI_MODEL`**（既定の値は持たない）。モデルの既定の値を持たないのは、会社を比べるために、使うモデルを本番の `.env` で必ず選んでもらうため（空ならボタンを出さない）
- 呼び出し：その場で呼ぶ（キューは使わない）。**3 社とも**、待ち時間の上限 60 秒・再試行しない・出す長さの上限 **8192 トークン**（**2026-10-20 変更**：3 社にそろえた。同じ日に、2026-10-20 の実際の AI での確かめで、Gemini〔gemini-2.5-pro〕は答えと考えた分を合わせて 2722 トークンを使い、3000 では答えが途中で切れたり空になったりするおそれがあったため。Gemini 2.5 や OpenAI の推論するモデルは、考えた分も上限に含まれる。上限は 3000 から 8192 に上げた。3 社で同じ値にして比べる条件をそろえ、`PersonalityEvaluationPrompt::MAX_OUTPUT_TOKENS` の 1 か所で決めて 3 つの実装がそこから読む〔Claude の `maxTokens`・OpenAI の `max_completion_tokens`・Gemini の `generationConfig.maxOutputTokens`〕。答えの長さは指示文〔800 字・300 字程度〕で決まり、料金は使った分だけなので、上限を上げても費用は増えない。考える量を抑える設定〔Gemini の `thinkingBudget`・OpenAI の `reasoning_effort`〕は足さない）。Claude は、SDK 0.6.0 の timeout の指定が HTTP の呼び出しに使われないので、時間切れを付けた Guzzle を transporter として渡す（SDK の既定は 2 回まで再試行するので 0 にする）。OpenAI は時間切れを付けた Guzzle を HTTP クライアントとして渡す（openai-php は再試行しない）。Gemini は Laravel の HTTP クライアントの timeout（再試行は付けない）
- **AI に渡すもの**（**2026-10-19 追加**：2026-10-19 のユーザーレビューで、AI が見出しや太字を Markdown の記号（`#`・`**`・`---` など）で書いて返し、アドバイスの欄に記号がそのまま入り、公開すると会員様の画面（S-1418）にも記号が出てしまうため）：書式の決まり（Markdown の記号を使わず普通の文章で書く。要件定義書 6-16-19）を **system（システムプロンプト）**に、指示文（データを差し込んだもの）を今までどおり**ユーザーの発言**に入れる。決まりの文は AI の会社に依らない `PersonalityEvaluationPrompt::FORMAT_RULES` の 1 か所に持ち、会社ごとの実装はそれを渡すだけにする（Gemini を足すときも同じ決まりを使う）。返事は `EvaluationDraft::fromResponse()` で「#####」で分けたあと、`EvaluationDraft::stripMarkdown()` で念のため Markdown の記号を外す
- **止まった理由の扱い**（**2026-10-20 追加**：2026-10-20 のユーザーレビューで、アドバイスは会員様に見せる文なので、長さの上限などで途中で切れた文が欄に入り、そのまま公開してしまうのを防ぐため。経緯：その前は、止まった理由を見ず、答えが少しでもあれば成功として欄に入れていた（答えが空のときだけ失敗））：3 社とも、返事の止まった理由が「最後まで書き終えた」でなければ、答えがあっても失敗にする。「最後まで書き終えた」の値は、会社ごとに公式の資料・SDK で確かめて各実装の `COMPLETED_STOP_REASONS` に持つ（Claude は `end_turn`・`stop_sequence`、OpenAI は `stop`、Gemini は `STOP`。Claude は anthropic-ai/sdk 0.6.0 の `StopReason`〔`end_turn`・`max_tokens`・`stop_sequence`・`tool_use`・`pause_turn`・`refusal`〕、OpenAI は API の定義〔openapi.yaml の `finish_reason`：`stop`・`length`・`tool_calls`・`content_filter`・`function_call`〕、Gemini は API の資料〔`FinishReason`：`STOP`〈自然な止まり方、または指定した停止の文字列〉のほか、`MAX_TOKENS`・`SAFETY`・`RECITATION`・`CONTINUATION` など〕）。判定と失敗のログは AI の会社によらない `EvaluationDraft::ensureCompleted()` の 1 か所で、各実装は答えを「#####」で分ける前に呼ぶ。失敗にしたときのログ（error）には、結果の id・AI の名前・モデル・止まった理由・入力と出力のトークン数・考えた分のトークン数・かかった時間を残す（成功のときは今までどおり info に同じ項目）
- ログ：結果の id・**AI の名前**・モデル・入力と出力のトークン数・かかった時間・止まった理由だけ（送った文・返ってきた文・名前・API キーは残さない。失敗のときのエラーの内容は API キーを伏せる）。アクセスログには記録しない（**2026-10-20 変更**：AI の名前を足した）
- **未決事項**：本番で使い始める前に、プライバシーポリシーに外部の AI（**Anthropic・OpenAI・Google の 3 社**。**2026-10-20 変更**：その前は Anthropic だけ）で分析することを書き足す必要がある。最終的に 1 社に絞ったら、その会社だけにしてよい

### 2-6. ログと個人情報の扱い

- **方針**：ログには、会員・トレーナーなどを **ID で記録**し、メールアドレス・氏名・電話番号・住所・トークン・トークンを含む URL は**直接書かない**。障害の調査は ID と `storage/logs/laravel-YYYY-MM-DD.log` を手掛かりに行う。
- **メールアドレスの伏せ字（2026-10 追加）**：ログに書く直前に、メールアドレスを `***@ドメイン` に置き換える。
  - 仕組みのクラス: `app/Logging/MaskSensitiveData.php`。Monolog の processor として LogRecord の `message`・`context`・`extra` をたどり、文字列中のメールアドレスを置換する。配列は入れ子を深くたどる。
  - **例外（`Throwable`）** の扱い：`context` の中の例外は、そのままだと Monolog の `(string)$e` でスタックトレースと一緒にメアドが出てしまうので、`['class', 'message'（伏せ字後）, 'file', 'line', 'trace'（伏せ字後）]` の配列に置き換える。前の例外（`getPrevious()`）があれば `previous` キーに同じ形で添える。クラス名・ファイル・行は残すので、どこで何の例外が起きたかの調査には十分。
  - 設定の場所：`config/logging.php` の `single`・`daily` チャンネルに `tap`（`App\Logging\MaskSensitiveData::class`）で登録。本番は `LOG_CHANNEL=stack` ＋ `LOG_STACK=daily` のため、`daily` に効けば本番の書き先（`storage/logs/laravel-YYYY-MM-DD.log`）が守られる。
  - **`mail` チャンネルには適用しない**：`MAIL_MAILER=log` でローカル確認する場面では、メール本文（URL 等）・宛先をそのまま見たいため。ローカルでのメール確認の動線を保つ。
  - 伏せ字の判定は、一般的なメール形式（`ローカル部@ドメイン.トップレベル`）を拾う正規表現で、過剰に拾いすぎない（URL のクエリ・SSH の `user@host`〔TLD なし〕・`@mention`〔ドットなし〕は対象外）。
- **メールアドレス以外の個人情報・トークンは、現状のコードでは直接ログに書いていない**：各 `Log::…` の context は `client_id`／`trainee_id`／`media_record_id`／`audio_record_id` などの ID と、`$e->getMessage()`／`'exception' => $e`／ファイルパス（UUID）／`exit_code`／`stderr` などに限られる（調査時に全呼び出しを棚卸し。2026-10）。新規に `Log::…` を書くときも、この方針を守る。

### 2-7. 例外の扱い（ページの有効期限切れ 419。2026-10-21 追加）

- **理由**：2026-10-21：本番で会員様が 419 のエラーページで迷ったため。タブを 2 つ開いていた・ログイン画面を長く開いたまま・ログアウト後の［戻る］などで起きる。419 は、送ったフォームの CSRF トークンが今のセッションのトークンと違うときに出る
- **場所**：`bootstrap/app.php` の `withExceptions` の `render`。Laravel が `TokenMismatchException` を 419 の `HttpException` に置き換えたあとに来る。
  1. 愛犬アンケートの送信（`client-portal/intake-survey/*`）：専用のページ（2026-10 から）
  2. 愛犬性格診断の送信（POST `client-portal/personality-diagnosis/*`）：回答を入れたまま画面を出し直す（2026-10 から）
  3. そのほか：`App\Support\SessionExpiredResponder::respond()`。前の例外が `TokenMismatchException` で、JSON を求めていない（`expectsJson()` でない）ときだけ扱い、
     ログアウト・ログイン・そのほかのフォームで分けてリダイレクトする（screen-design.md「419（ページの有効期限切れ）のときの戻し方」）。扱わないときは null を返し、Laravel の既定（JSON の 419・エラーページ S-0103）になる
- **送ったものの見分け方**：ログアウトはルートの名前（`logout`・`client-portal.logout`）、ログインは URL（POST `login`・`client-portal/login`。トレーナーの POST のルートには名前がないため）
- **戻り先**：`Referer` が同じスキーム・ホストで、GET のルートに当たるときだけ。当たったルートのミドルウェアに `auth`・`auth:client` があり、その側でログインしていなければ、
  `url.intended` に戻り先を入れてその側のログイン画面へ。戻り先がなければ送った URL（GET で開けるとき）、それもなければ `ErrorPageSide` でその側のログイン画面へ
- リダイレクトは例外の処理の中で返すが、セッション（StartSession）の中なので、フラッシュ・入力の値（`withInput`）・ログアウトのセッションの作り直しはふだんどおり保存される
- **トークンの取り直し**（**2026-10-21 追加**：2026-10-21：録音のアップロードが 419 になると、画面のトークンが古いままで［もう一度送る］が失敗し続け、読み込み直すとブラウザのメモリにある録音が消えたため）：GET `/csrf-token`（ルート名 `csrf-token`。トレーナー側のログインの要るグループ）が `{"token": "…", "user_id": …}` を返す。
  ログインが切れていれば `auth` のミドルウェアが JSON の 401 を返す。画面の JS は `resources/js/csrf-token.js` の `fetchWithCsrfRetry`（419 なら取り直して 1 回だけ送り直す）・`refreshCsrfToken` を使う。
  録音の送信そのものが 401（ログインが切れていた）のときも、取り直しの 401 と同じく、一時保存とログインの案内に進む（`resources/js/recording-upload.js`）。
  今使っているのは録音の送信（S-0502）だけ。AI の自動生成（S-0313）・メディアの更新・削除・登録（S-1302）・音声記録一覧の保存・文字起こし（S-0505）にも使える
- **ブラウザに画面を残さない**（**2026-10-21 追加**：2026-10-21：ログアウトのあとにブラウザの［戻る］を押すと、ログイン中の古い画面が入力ごとそのまま出たため。共用の端末や家族のスマホで、会員様・愛犬の情報が見えないようにする。古い画面から送って 419 になることも減らす）：`App\Http\Middleware\PreventPageCache` を `web` のグループに足し（`bootstrap/app.php`）、`Cache-Control: no-store, private` を付ける。
  ファイルを返すレスポンス（`BinaryFileResponse`・`StreamedResponse`。音声の再生の Range のリクエストなど）と、`Cache-Control` を意図して付けたレスポンス（既定の `no-cache, private` 以外。今はない）には付けない。
  `auth` のミドルウェアより外側で動かす（`prependToPriorityList`）ので、ログインしていないときのログイン画面へのリダイレクト・JSON の 401 にも付く。どのルートにも当たらない 404 には届かない（個人情報を出さない）。
  ブラウザが［戻る］で画面をそのまま戻した（bfcache）ときは、`layouts.app`・`layouts.client` の `pageshow`（`event.persisted`）で読み込み直す。録音実行（S-0502）は読み込み直さない
- **録音の一時保存**（**2026-10-21 追加**）：ブラウザの IndexedDB（データベース `trs01-pending-recordings`・ストア `recordings`）に、録音（Blob）・形式・ファイル名・録音した日時・送り先の会員の ID・録音したトレーナーの ID を保存する（会員名は保存しない）。
  保存するのは録音を止めて送る前（送信中に画面が閉じても残るように）。消すのは送信に成功したときと、［破棄する］を押したとき。読むときはログイン中のトレーナーの ID で絞る。
  IndexedDB が使えない（開けない・3 秒で開けない）ときは保存せず、メモリだけで動く。サーバーには何も足さない（録音はアップロードに成功するまでサーバーにない）
- **セッションの設定**（**2026-10-21 変更**：会員様は月に 1 回でも開けばログアウトしないように、トレーナーは 1 日 1 回はログインし直すように〔夜から翌朝まで 8 時間以上あくので、毎朝ログインし直すことになる〕。その前の既定はトレーナー 120 分・会員 60 分）：セッションの長さは `SESSION_LIFETIME` ではなく、
  役割ごとの `TRAINER_SESSION_LIFETIME`（既定 480 分＝8 時間）・`CLIENT_SESSION_LIFETIME`（既定 43200 分＝30 日）が使われる（`ConfigureSessionByRole` が上書きする。config/session_roles.php）。
  どちらも**最後に使ってから**数える（使うたびに、セッションの表の `last_activity` と Cookie の期限〔今＋長さ〕が延びる。Laravel の `StartSession`・`DatabaseSessionHandler`）。ログインしてからの長さは決めない
  （同じ日の見直しで、トレーナーは「ログインしてから 12 時間」でも切る仕組み〔`EnforceAbsoluteSessionLifetime`・`TRAINER_SESSION_ABSOLUTE_LIFETIME`〕を足したが、設定の値が増えて分かりにくくなるため取りやめた）
  - **期限切れのセッションの掃除**：会員様側・トレーナー側で同じ `sessions` の表を使い、掃除（`lottery`）はそのリクエストの側の長さで古い行を消す。
    短いほう（トレーナー側。8 時間）のリクエストで掃除すると、8 時間使っていない会員様（30 日）のセッションまで消えてしまうため、掃除は長いほう（会員様側）のリクエストでだけ行う
    （`ConfigureSessionByRole` が、ほかの役割より短い役割の `session.lottery` を [0, 100] にする）。トレーナー側の切れた行は、会員様側の掃除（30 日）まで表に残るが、読むときに切れていると判定されるので使われない。
    その前（2026-10-21 まで）は、会員様側の掃除（60 分）が、60〜120 分使っていないトレーナーのセッションを消していた
  - **ほかの端末のセッションを切る**（会員様側）：会員様側のログインの要るルートに `auth.session`（Laravel の `AuthenticateSession`）を付ける。セッションにパスワードの印（`password_hash_client`）を入れ、
    パスワードが変わっていたらその端末をログアウトさせる。`auth:client` が既定の guard を会員様側に切り替えたあとに動くので、会員様側の guard で比べる。
    パスワードの変更（S-1410）では、変えた端末は応答のときに新しい印が入るのでログインしたまま。パスワードの再設定（S-1408。ログインの要らない画面）では、同じブラウザでその会員様がログインしていれば、
    新しい印を入れてログインしたままにする（`Client\PasswordResetController`）。`Auth::logoutOtherDevices` は使わない（今のパスワードを聞いた上で同じパスワードで掛け直すためのもので、パスワードを変えるときは要らない）
`SESSION_SAME_SITE` は既定の `lax`、
  `SESSION_EXPIRE_ON_CLOSE` は既定の false。「ログインしたままにする」はない

## 3. 設定値

コード中にハードコードしないアプリケーション設定値。すべて `config/` 配下の PHP 設定ファイルに定数として集約し、コントローラやサービスからは `config()` ヘルパー経由で参照する。

### 3-1. トークン有効期限

| 設定キー | 値 | 用途 |
|---|---|---|
| `client_tokens.email_registration_expires_days` | 7 | メールアドレス登録用 URL（マイページ登録のご案内）のトークン（DS-0700 `client_email_registration_tokens.expires_at`）の有効日数。期限は発行した日から 7 日後の日の終わり（23:59:59）。**ログイン用リンク（DS-0600）にも同じ期限が適用される**（下記「期限の考え方」参照）（**2026-10-18 変更**：2026-10-18 のユーザーレビューで、3 日では短いため 7 日にした。その前は 3 日。すでに発行した URL の期限は変えない） |
| `client_tokens.email_change_confirm_expires_days` | 3 | ログイン後にメールアドレスを変更する際に新しいアドレスへ送るメールアドレス確認リンク（DS-0800 `client_email_change_tokens.expires_at`）の有効日数。メールアドレス登録用 URL とは無関係に発行されるため、独立した設定値を持つ |
| `client_tokens.password_reset_expires_days` | 3 | パスワードを忘れたお客様に送るパスワード再設定リンク（DS-0900 `client_password_reset_tokens.expires_at`）の有効日数。他のトークン（DS-0600 / DS-0700 / DS-0800）とは無関係に発行されるため、独立した設定値を持つ |
| `client_tokens.intake_survey_expires_days` | 7 | 愛犬アンケート用 URL（DS-1000 `trainee_intake_survey_tokens.expires_at`）の有効日数。期限は発行した日から 7 日後の日の終わり（23:59:59）（**2026-10-19 追加**：2026-10-19 のユーザーレビューで、期限がないとお客様が答えるのを忘れてしまうので、マイページ登録のご案内と同じく 1 週間の有効期限を付けた） |
| `client_tokens.personality_diagnosis_expires_days` | 7 | 愛犬性格診断用 URL（DS-1100 `trainee_personality_diagnosis_tokens.expires_at`）の有効日数。期限の決め方は愛犬アンケートと同じ（**2026-10-19 追加**） |

**期限の考え方**：

- **メールアドレス登録用 URL の期限が、初回設定が完了するまでの全体の期限になる**
- ログイン用リンク（DS-0600）は、対応するメールアドレス登録用トークン（DS-0700）の `expires_at` を**そのまま引き継ぐ**（お客様がメールアドレスを登録した時点から数え直さない）
- お客様の操作（メールアドレスの入力・入力し直し）で期限は延びない
- **期限が新しく 7 日になるのはトレーナーが URL を発行し直したときだけ**（**2026-10-18 変更**：その前は 3 日）
- 期限は**発行した日から 7 日後の日の終わり（23:59:59。アプリの時間帯＝日本時間 `Asia/Tokyo`）**（例：10/18 の何時に発行しても → 10/25 23:59:59 まで。10/26 0:00 から期限切れ）。画面・文面・初回設定のメールには日付だけを「2026年10月25日（日）まで」と出す（**2026-10-18 変更**：2026-10-18 のユーザーレビューで、7 日後の日の終わり〔23:59:59。日本時間〕までにした。文面には日付だけ〔「2026年10月25日（日）まで」〕を出すので、その日のうちは使えるようにそろえるため。その前は発行した時刻の 7 日後の同じ時刻で切れていた〔10/18 15:00 に発行 → 10/25 15:00 で切れる〕。すでに発行した URL の期限は変えない）
- 期限切れの判定は秒の単位で比べる（今の時刻の秒より前の期限なら期限切れ。23:59:59 のうちは使え、翌日 0:00:00 から使えない。`ClientEmailRegistrationToken` に 1 か所にまとめ、ログイン用リンクの判定も同じものを使う）
- **設定値も 1 つ**（`client_tokens.email_registration_expires_days`）に集約。ログイン用リンク専用の設定値は持たない

**愛犬アンケート用 URL（DS-1000 `trainee_intake_survey_tokens`）と愛犬性格診断用 URL（DS-1100 `trainee_personality_diagnosis_tokens`）の有効期限**（**2026-10-19 変更**：2026-10-19 のユーザーレビューで、期限がないとお客様が答えるのを忘れてしまうので、マイページ登録のご案内と同じく 1 週間の有効期限を付けた）：

- 有効期限は、発行した日から 7 日後の日の終わり（23:59:59。日本時間）。マイページ登録のご案内と同じ決め方・同じ判定（秒の単位で比べる）。作り方・判定・「期限内だけ」の絞り込みは 3 つの案内（マイページ登録・愛犬アンケート・愛犬性格診断）で 1 つの部品を共通に使う（`App\Support\InvitationExpiry` と、モデルに付ける `App\Models\Concerns\ExpiresAtEndOfDay`）。日数は上の表のそれぞれのキー
- すでに発行した案内（期限を付ける前のもの）は期限なし（`expires_at` が NULL）のままで、今までどおり答えるまで使える（期限が空の案内は期限切れにならない）
- 期限が切れた案内は「回答待ち」に数えない（会員詳細は［…の案内を発行］に戻り、マイページのお知らせも出さない）。行は消さずに残す

以下は 2026-10-19 より前の扱い（経緯）。**愛犬アンケート用 URL と愛犬性格診断用 URL は有効期限を持たない**（**2026-10 追加**）：

- 回答の送信で使い切り（`answered_at` を記録）、放置されたものはトレーナーの取消で削除する（物理削除）。そのため上の表に設定値を置かない
- 期限を設けない理由：メールアドレス登録用 URL はアカウントを開設できるため、第三者に渡ると成りすましの危険がある。一方、愛犬アンケート用 URL は回答を受け付けるだけで、画面に個人情報を出さず、送信すれば使い切りになる。危険の大きさが違うため（requirements.md 6-15-17 備考）

**その他**：

- 有効期限は現在日時からの経過日数で算出する（`now()->addDays(config('client_tokens.email_registration_expires_days'))` 等）
- **1 か所（`config/client_tokens.php`）で管理し、コントローラ・モデル・シーダーからハードコードしない**。段階 4-1 以前は 72 時間のハードコードが `ClientViewReleaseController` に埋め込まれていたが、廃止に伴って設定ファイルに移す

### 3-2. クライアントポータルのブランド・法務関連 URL

| 設定キー | env | 既定 | 用途 |
|---|---|---|---|
| `app.client_portal_name` | `CLIENT_PORTAL_NAME` | 「トレーニング記録」 | ヘッダー帯のワードマーク・ブラウザタイトル。Blade にベタ書きしない |
| `app.client_portal_company` | `CLIENT_PORTAL_COMPANY` | null | pre-auth フッターのトレーニング提供会社名（`&copy; YYYY {会社名}`）。null/空なら `<footer>` ブロックごと出力しない。**メールの件名の「【事業者名】」および差出人（From）の表示名にも使う**（null/空なら「【】」は付けず、表示名を付けない。詳細は client-portal-design-plan.md §6-1・§6-1-1） |
| `app.client_portal_logo` | `CLIENT_PORTAL_LOGO` | `/images/mirai-dog-wellness-logo.png`（**2026-10-18 変更**：その前は null） | ヘッダー帯左のロゴ画像 URL（`public/` からの相対または絶対）。`public/` の中の画像なら `<img>` の width・height を画像のファイルから読む（screen-design.md 2-1-3）。空ならテキスト（プロダクト名）を出す |
| `app.client_portal_privacy_url` | `CLIENT_PORTAL_PRIVACY_URL` | null | プライバシーポリシー文書の URL。お客様が最初に個人情報を預ける画面（S-1405 メールアドレス登録・S-1403 マイページ登録・S-1413 愛犬アンケート回答・S-1415 愛犬性格診断回答）で、送信ボタンの手前に同意文を表示するときに使う。**null/空なら同意文のブロックごと出力しない**（詳細は requirements.md 6-15-13） |
| `app.client_portal_reply_to` | `CLIENT_PORTAL_REPLY_TO` | null | お客様に送るメールの Reply-To（返信先）アドレス。お客様が受信メールに返信したときの届き先。**null/空なら Reply-To ヘッダを付けない**（返信は From アドレスに届く）。従前は開発会社アドレスがハードコードされていたが、お客様の返信は事業者に届くべきで、事業者側の問い合わせアドレスが確定するまでは空にしておく。詳細は client-portal-design-plan.md §6-1-1 |

**取り扱いの共通ルール**：
- Blade からは `config('app.xxx', '既定')` で参照する
- 値が空のときの挙動は Blade 側で `@if(config('app.xxx'))` によりブロックごと出力しない設計
- 将来「利用規約」など同じ扱いの URL を追加する場合、`client_portal_terms_url` の形で並べて増やせる
- **メール系の設定値**（`client_portal_company` の表示名利用、`client_portal_reply_to`）は共通ヘルパー `App\Mail\ClientMailEnvelope::build($topic): Envelope` に集約されており、5 通のお客様向け Mail クラスすべてが 1 か所の変更で追随する

