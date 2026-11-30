<?php

namespace App\Models;

use App\Services\ContractTicketService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * クライアントモデル
 *
 * 柱2（クライアント閲覧機能）向けに Authenticatable を継承。
 * トレーナー用の web guard とは別 guard で認証する前提のため、
 * config/auth.php での guard/provider 定義は塊C で行う。
 */
class Client extends Authenticatable
{
    /*
    |--------------------------------------------------------------------------
    | クライアント状態（段階 4-2）
    |--------------------------------------------------------------------------
    | 4 状態はカラムを持たず、email・password・メールアドレス登録用トークンの
    | 有無から導出する。判定順序と期限判定元は screen-design.md の
    | S-0305 状態一覧を唯一の正とする。
    */

    public const STATUS_IN_USE = 'in_use';                    // 利用中
    public const STATUS_AWAITING_SETUP = 'awaiting_setup';    // 初回設定待ち
    public const STATUS_AWAITING_EMAIL = 'awaiting_email';    // メールアドレス登録待ち
    public const STATUS_NO_EMAIL = 'no_email';                // メールアドレスなし

    /**
     * missingContactDetails() の値の、トレーナー側の表示名（2026-10-28 追加。S-0201「連絡先が未入力の会員」の未入力のバッジ）
     */
    public const MISSING_CONTACT_LABELS = [
        'address' => '住所',
        'phone' => '電話番号',
    ];

    use HasFactory;

    protected $fillable = [
        // 内部ID
        'internal_id',
        // カテゴリー1: 基本情報
        'initial_consultation_date', 'last_name', 'first_name',
        'last_name_kana', 'first_name_kana',
        'primary_trainer_id',
        // カテゴリー2: 連絡先
        // phone2 は緊急連絡先（ご家族等）の電話番号（2026-10-17 変更。列の名前は変えない）。続柄は emergency_contact_relationship
        'phone1', 'phone2', 'emergency_contact_relationship', 'email',
        'postal_code', 'address1', 'address2', 'address3', 'address4',
        // クライアント閲覧機能（柱2）
        'password',
        // 最終更新者
        'updated_by',
    ];

    protected $hidden = [
        'password',
    ];

    protected function casts(): array
    {
        return [
            'initial_consultation_date' => 'date',
            'password' => 'hashed',
        ];
    }

    /**
     * email の空文字を NULL に正規化する。
     *
     * clients.email には UNIQUE 制約があり、MySQL は NULL を重複扱いしないが
     * '' は普通の値として重複扱いする。フォーム未入力を '' で保存すると2件目で
     * UNIQUE 違反になるため、モデル層で '' → NULL に統一する。
     */
    public function setEmailAttribute($value): void
    {
        $this->attributes['email'] = ($value === '' || $value === null) ? null : $value;
    }

    /**
     * 郵便番号を保存時に整形する。
     * 入力形式にかかわらず、数字7桁が抽出できれば「3桁-4桁」のハイフン区切りに統一する。
     * 空・null はそのまま null にする。7桁が抽出できない場合は入力値をそのまま保持
     * （バリデーションで7桁のみ許可しているため、通常ここには7桁の値のみ到達する）。
     */
    public function setPostalCodeAttribute($value): void
    {
        if ($value === null || $value === '') {
            $this->attributes['postal_code'] = null;
            return;
        }
        // 数字だけを抽出
        $digits = preg_replace('/[^0-9]/', '', $value);
        if (strlen($digits) === 7) {
            $this->attributes['postal_code'] = substr($digits, 0, 3) . '-' . substr($digits, 3);
        } else {
            // 7桁でない場合は入力値をそのまま保持（バリデーション通過後は通常到達しない）
            $this->attributes['postal_code'] = $value;
        }
    }

    /**
     * 氏名（フルネーム）
     */
    public function getFullNameAttribute(): string
    {
        return $this->last_name . ' ' . $this->first_name;
    }

    /**
     * 氏名かな（フルネーム）
     */
    public function getFullNameKanaAttribute(): string
    {
        $kana = trim(($this->last_name_kana ?? '') . ' ' . ($this->first_name_kana ?? ''));
        return $kana ?: '';
    }

    /**
     * 緊急連絡先（ご家族等）の表示の値（電話番号 phone2 と続柄 emergency_contact_relationship をひとまとまりに出す）。
     *
     * 会員詳細（S-0305）と会員側の登録情報（S-1406）で使う（2026-10-18 追加。続柄が別の項目として並ぶと、
     * 緊急連絡先の方の続柄だとわからなかったため）。括弧は全角。電話番号は入力されたとおりに出す。
     * - 両方：「090-1234-5678（母）」
     * - 電話番号だけ：「090-1234-5678」
     * - 続柄だけ：「（続柄：母）」（まれなので、続柄だとわかる形にする）
     * - どちらもない：null（ほかの空の項目と同じく、値を空にする）
     */
    public function getEmergencyContactDisplayAttribute(): ?string
    {
        $phone = (string) $this->phone2;
        $relationship = (string) $this->emergency_contact_relationship;

        if ($phone === '') {
            return $relationship === '' ? null : '（続柄：'.$relationship.'）';
        }

        return $relationship === '' ? $phone : $phone.'（'.$relationship.'）';
    }

    /**
     * 一覧表示用の氏名
     */
    public function getDisplayNameAttribute(): string
    {
        return $this->full_name;
    }

    /**
     * 一覧表示用のかな
     */
    public function getDisplayNameKanaAttribute(): string
    {
        return $this->full_name_kana;
    }

    /**
     * 会員一覧（S-0304）のトレーニー列の表示文字列を組み立てる。
     *
     * 形式：「名前（犬種、性別）」。犬種・性別が両方あれば「、」で区切る。
     * 片方のみなら単独で括弧内に置く。両方未登録なら括弧ごと省略して名前だけ。
     * 複数のときは「／」で区切る（括弧内の「、」との入れ子を避けるため別記号を採る）。
     * 例：「アイ（トイプードル、女の子）／エマ（プードル、女の子）」／「モモ（ミックス）」／「ハナ」／（トレーニーがいなければ空文字）
     *
     * N+1 を避けるため呼び出し側で `trainees` を eager load しておくこと
     * （`ClientController::index()` で `with(['primaryTrainer', 'trainees'])`）。
     * 性別の日本語化は `Trainee::sex_label` アクセサに委譲する。
     *
     * 詳細は screen-design.md S-0304 設計方針「『トレーニー』列を追加」参照。
     */
    public function getTraineesLabelAttribute(): string
    {
        return $this->trainees->map(function ($trainee) {
            // 犬種と性別（日本語ラベル）を空でないものだけに絞る。
            // 「アイ（—）」のような空の括弧を作らないため、未登録の要素は落とす。
            $parts = array_filter([$trainee->breed, $trainee->sex_label]);
            // 名前が未登録なら「名前未登録」（§2-4 の例外。2026-10 追加）。一覧のセルでは他の文字と
            // 同じ色で出す（一部だけ薄くすると読みにくいため）。括弧は重ねない（「名前未登録（トイプードル、男の子）」）
            if (empty($parts)) {
                // 犬種も性別もなし → 括弧ごと省略して名前だけ
                return $trainee->display_name;
            }
            return $trainee->display_name . '（' . implode('、', $parts) . '）';
        })->implode('／');
    }

    /**
     * 「トレーニー名：会員名」の表示文字列（2026-11 追加。メディア一覧 S-1302 のカードとメディア詳細 S-1302-M01）。
     *
     * - 1 つ：「アイ：大内 佳和」
     * - 複数：「アイ、アムロ：大内 佳和」（登録順。trainees リレーションの並び）
     * - 名前未登録のトレーニーは「名前未登録」（Trainee::display_name。§2-4）：「名前未登録：大内 佳和」
     * - トレーニーなし：「大内 佳和」（会員名だけ）
     *
     * 区切りは全角のコロン「：」で、前後に空白は入れない。2026-11 変更：最初は「アイ（大内 佳和）」の形だったが、
     * メディア一覧のカードで表示名の「(元ファイル名)」の続きに見えたため括弧をやめ、「大内 佳和：アイ」にした。
     * 実機で確かめたうえで、トレーニーを先にしてこの形にした。
     * 会員名は display_name を trim する（名が空のとき末尾に空白を残さない）。敬称は付けない。
     * N+1 を避けるため、呼び出し側で trainees を eager load しておくこと
     * （MediaRecordController::index() の trainingRecords.client.trainees）。
     * 組み立ては設計書 screen-design.md S-1302「トレーニー・会員の表示の組み立て」
     */
    public function traineesWithNameLabel(): string
    {
        $clientName = trim($this->display_name);
        if ($this->trainees->isEmpty()) {
            return $clientName;
        }

        return $this->trainees->map(fn ($trainee) => $trainee->display_name)->implode('、').'：'.$clientName;
    }

    /**
     * 主担当トレーナー
     */
    public function primaryTrainer(): BelongsTo
    {
        return $this->belongsTo(Trainer::class, 'primary_trainer_id');
    }

    /**
     * トレーニング記録
     */
    public function trainingRecords(): HasMany
    {
        return $this->hasMany(TrainingRecord::class);
    }

    /**
     * トレーニー（D-0700）
     *
     * 並び順は登録順（`id` 昇順）。トレーニーが複数いるのは稀で `display_order` を
     * 持たないため、登録順で足りる（設計書 requirements.md 6-16、db-schema.md D-0700 注記）。
     */
    public function trainees(): HasMany
    {
        return $this->hasMany(Trainee::class)->orderBy('id');
    }

    /**
     * 会員の削除を断る文言（要件定義書 6-3-5）。
     *
     * 利用 → 契約 → トレーニング記録 → 音声記録 → トレーニー（空のトレーニーも含む）の順に調べ、
     * 最初に当てはまったもの 1 つの「この会員には○○が登録されているため削除できません。」を返す。どれもなければ null。
     * 利用を残したままトレーニーや契約を先に消すと、利用のひも付きが外れる（トレーニーなし・未割り当てになる）ため、
     * 利用をトレーニー・契約より先に調べる。
     * 判定はこの 1 か所にまとめ、ClientController::destroy と会員詳細（S-0305）の削除の確かめの両方で使う。
     * 2026-11 変更：その前は トレーニング記録 → トレーニー・契約・利用 → 音声記録 の順で、
     * トレーニー・契約・利用は登録されているものを「・」でつないだ 1 つの文言にまとめていた
     * （その判定は traineeContractUsageDeletionBlockedMessage で、トレーニング記録・音声記録はコントローラと Blade に別に書いていた）
     */
    public function deletionBlockedMessage(): ?string
    {
        // 判定は上から順に行い、最初に当てはまったところで止める（後ろのクエリは流さない）
        $checks = [
            '利用' => fn () => $this->usages()->exists(),
            '契約' => fn () => $this->contracts()->exists(),
            'トレーニング記録' => fn () => $this->trainingRecords()->exists(),
            '音声記録' => fn () => $this->audioRecords()->exists(),
            'トレーニー' => fn () => $this->trainees()->exists(),
        ];

        foreach ($checks as $label => $check) {
            if ($check()) {
                return 'この会員には'.$label.'が登録されているため削除できません。';
            }
        }

        return null;
    }

    /**
     * 利用を登録するときの「トレーニー」の初期値（2026-11 追加。設計書 S-0305-M05・requirements.md 6-17-4）。
     *
     * - 空でないトレーニー（Trainee::scopeNotBlank）が 1 つだけ → そのトレーニー
     * - 空でないトレーニーがなく、トレーニーが全体で 1 つだけ → そのトレーニー
     * - それ以外 → null（初期選択なし）
     *
     * 既存の利用の移し替え（2026_11_21_000001 のマイグレーション）と同じ規則
     */
    public function defaultUsageTraineeId(): ?int
    {
        $nonBlankIds = $this->trainees()->notBlank()->pluck('id');
        if ($nonBlankIds->count() === 1) {
            return (int) $nonBlankIds->first();
        }
        if ($nonBlankIds->count() === 0) {
            $allIds = $this->trainees()->pluck('id');
            if ($allIds->count() === 1) {
                return (int) $allIds->first();
            }
        }

        return null;
    }

    /**
     * 残り回数（契約回数の合計 − 利用の件数）。契約も利用も 0 件なら null。
     *
     * 会員一覧（S-0304）で `ClientController::index()` の addSelect が付ける
     * `contract_total`（契約回数の SUM）/ `usage_total`（利用の COUNT(*)。利用 1 件は 1 回分）から求める。
     * 規則は会員詳細と同じ `ContractTicketService::remaining()` に寄せる。
     */
    public function getRemainingCountAttribute(): ?int
    {
        $contractTotal = $this->getAttribute('contract_total');
        $usageTotal = $this->getAttribute('usage_total');

        return ContractTicketService::remaining(
            $contractTotal === null ? null : (int) $contractTotal,
            $usageTotal === null ? null : (int) $usageTotal,
        );
    }

    /**
     * 契約（D-0900）
     *
     * 並び順は割り当てルールと同じ契約日の昇順（同じ日は `id` の昇順）。
     * 回数券型の表示データは ContractTicketService で組み立てる
     * （設計書 screen-design.md S-0305 セクション5「割り当てルール」）。
     */
    public function contracts(): HasMany
    {
        return $this->hasMany(ClientContract::class)
            ->orderBy('contracted_on')
            ->orderBy('id');
    }

    /**
     * 住所・電話番号を入れてもらう会員か（契約か利用が 1 件以上ある。2026-10-28 追加）。
     * 有効期限切れ・回数を使い切った契約も、契約を消して「契約なし」で残った利用も数える。
     * 契約か利用がある会員は、トレーニングを実施している、または予定があるので、緊急時の連絡先が要る。
     * 使う場所：S-1402「ご連絡先の登録のお願い」・S-1411 の必須（サーバー側と画面の必須の印）。S-0201 は下のスコープ。
     * 条件が変わっても直すのはここだけにする（その前は契約が 1 件以上〔hasContracts〕で、4 か所がそれぞれ呼んでいた）
     *
     * 条件は scopeRequiresContactDetails と互いに一致させること（片方だけ変えると、会員側とトレーナー側で対象がずれる）
     */
    public function requiresContactDetails(): bool
    {
        return $this->contracts()->exists() || $this->usages()->exists();
    }

    /**
     * 住所・電話番号を入れてもらう会員に絞る（契約か利用が 1 件以上ある。2026-10-28 追加）。
     *
     * 条件は requiresContactDetails() と互いに一致させること（片方だけ変えると、会員側とトレーナー側で対象がずれる）
     */
    public function scopeRequiresContactDetails(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->whereHas('contracts')->orWhereHas('usages');
        });
    }

    /**
     * まだ入っていない連絡先（2026-10-18 追加。設計書 S-1402「ご連絡先の登録のお願い」）。
     * 'address'：都道府県・市区町村・町名番地のどれかが空。'phone'：電話番号が空。並びは住所 → 電話番号（入力欄の並びと同じ）。
     * 郵便番号・建物名・部屋番号・緊急連絡先は見ない（任意のため）
     *
     * 見る項目は scopeContactMissing（トレーナー側のダッシュボード S-0201「連絡先が未入力の会員」の対象）と
     * 互いに一致させること（片方だけ変えると、会員側とトレーナー側で対象がずれる。2026-10-28）
     *
     * @return list<'address'|'phone'>
     */
    public function missingContactDetails(): array
    {
        $missing = [];
        if (blank($this->address1) || blank($this->address2) || blank($this->address3)) {
            $missing[] = 'address';
        }
        if (blank($this->phone1)) {
            $missing[] = 'phone';
        }

        return $missing;
    }

    /**
     * 住所・電話番号を入れてもらう会員（契約か利用がある）で、住所か電話番号が空の会員に絞る（2026-10-28 追加。設計書 S-0201「連絡先が未入力の会員」）。
     * 会員側の「ご連絡先の登録のお願い」（requiresContactDetails() と missingContactDetails()）と同じ条件。
     * 空は NULL と空文字の両方（missingContactDetails() の blank() に合わせる）。
     * 2026-10-28 変更：その前は scopeContactMissingWithContract で、契約が 1 件以上（whereHas('contracts')）だけを見ていた
     *
     * 住所・電話番号の見る項目は missingContactDetails() と互いに一致させること（片方だけ変えると、会員側とトレーナー側で対象がずれる）
     */
    public function scopeContactMissing(Builder $query): Builder
    {
        return $query
            ->requiresContactDetails()
            ->where(function (Builder $q) {
                foreach (['phone1', 'address1', 'address2', 'address3'] as $column) {
                    $q->orWhere(fn (Builder $q) => $q->whereNull($column)->orWhere($column, ''));
                }
            });
    }

    /**
     * 利用（D-1000）
     *
     * 並び順は利用日 → 開始時刻 → `id` の昇順（2026-11 変更：その前は利用日 → `id`。設計書 requirements.md 6-17-9）。
     */
    public function usages(): HasMany
    {
        return $this->hasMany(ClientUsage::class)
            ->orderBy('used_on')
            ->orderBy('start_time')
            ->orderBy('id');
    }

    /**
     * 音声記録（録音・アップロード・テキスト貼り付けで作られた音声記録）。
     * 削除条件（requirements.md 6-3-5）の存在判定に使う。audio_records.client_id の
     * 外部キーは ON DELETE RESTRICT のため、音声記録が残っている会員は削除できない。
     */
    public function audioRecords(): HasMany
    {
        return $this->hasMany(AudioRecord::class);
    }

    /**
     * メールアドレス登録用トークン（DS-0700）
     */
    public function emailRegistrationTokens(): HasMany
    {
        return $this->hasMany(ClientEmailRegistrationToken::class);
    }

    /**
     * ログイン用リンクトークン（DS-0600）
     *
     * お客様がメールアドレスを登録すると当該アドレスに送信される、開くと
     * 自動ログインして初回設定画面へ遷移するリンクのトークン。
     */
    public function loginLinkTokens(): HasMany
    {
        return $this->hasMany(ClientLoginLinkToken::class);
    }

    /**
     * メールアドレス変更トークン（DS-0800）＝メールアドレス確認リンク
     *
     * 段階 4-3 で追加。ログイン中のクライアントがメールアドレスを変更する際、
     * 新しいアドレス宛に送る確認リンクのトークン。
     */
    public function emailChangeTokens(): HasMany
    {
        return $this->hasMany(ClientEmailChangeToken::class);
    }

    /**
     * パスワード再設定トークン（DS-0900）＝パスワード再設定リンク
     *
     * 段階 4-4 で追加。パスワードを忘れたお客様がログイン画面から申し込む
     * 再設定リンクのトークン。ログインさせる働きは持たない・メールアドレスも変えない。
     */
    public function passwordResetTokens(): HasMany
    {
        return $this->hasMany(ClientPasswordResetToken::class);
    }

    /**
     * 最終更新者（トレーナー）
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Trainer::class, 'updated_by');
    }

    /**
     * 状態判定のための派生値を、サブクエリでまとめて先読みするスコープ。
     *
     * - has_active_email_reg_token：未使用・期限内の登録用トークンが 1 件でもあれば 1、なければ NULL
     * - latest_email_reg_expires_at：最新の未使用トークンの expires_at（なければ NULL）
     *
     * これで一覧描画時に行ごとの追加クエリが発生しない（N+1 を避ける）。
     * 単体取得（詳細画面など）は本スコープの代わりに loadStatusData() でも同じ 2 値を埋められる。
     */
    public function scopeWithStatusData(Builder $query): Builder
    {
        return $query->addSelect([
            'has_active_email_reg_token' => ClientEmailRegistrationToken::selectRaw('1')
                ->whereColumn('client_id', 'clients.id')
                ->where('is_used', false)
                ->unexpired()
                ->limit(1),
            'latest_email_reg_expires_at' => ClientEmailRegistrationToken::select('expires_at')
                ->whereColumn('client_id', 'clients.id')
                ->where('is_used', false)
                ->orderByDesc('id')
                ->limit(1),
        ]);
    }

    /**
     * 単体取得のインスタンスに、状態判定に必要な 2 値を埋め込む。
     * 一覧は withStatusData スコープを使うため、こちらは詳細画面等のワンショット用。
     * 再発行時に未使用トークンが物理削除される設計上、同時に存在する未使用トークンは
     * 常に高々 1 件のため、1 回のクエリで判定に必要な情報を取り切れる。
     */
    public function loadStatusData(): self
    {
        $token = $this->emailRegistrationTokens()
            ->where('is_used', false)
            ->orderByDesc('id')
            ->first();

        $this->setAttribute('latest_email_reg_expires_at', $token?->expires_at);
        $this->setAttribute(
            'has_active_email_reg_token',
            ($token && ! $token->isExpired()) ? 1 : null
        );

        // これらは DB カラムではない導出値。dirty 扱いにすると
        // 後続の update() で存在しないカラムへ書き込もうとしてエラーになるため、
        // original にも同期して「変更なし」の状態にする（scope 経由の hydrate と同じ扱い）。
        $this->syncOriginalAttribute('latest_email_reg_expires_at');
        $this->syncOriginalAttribute('has_active_email_reg_token');

        return $this;
    }

    /**
     * 4 状態のうち、どれに該当するかを返す。
     * 判定順序は screen-design.md §S-0305 状態一覧の定義に一致させる。
     */
    public function getStatusAttribute(): string
    {
        if ($this->password !== null) {
            return self::STATUS_IN_USE;
        }
        if ($this->email !== null) {
            return self::STATUS_AWAITING_SETUP;
        }
        // メールアドレス登録待ち: `is_used=false` の登録用トークンが 1 件以上ある
        // （期限内かどうかは問わない。期限切れ〔メールアドレス登録待ち（期限切れ）〕かは show_expired_note で判定）
        if ($this->getAttribute('latest_email_reg_expires_at') !== null) {
            return self::STATUS_AWAITING_EMAIL;
        }
        return self::STATUS_NO_EMAIL;
    }

    /**
     * 期限切れの状態か（「メールアドレス登録待ち（期限切れ）」「初回設定待ち（期限切れ）」のとき true）。
     * 名前は、期限切れを状態に添える注記として扱っていたときのもの（2026-11-26 に独立した状態にしたが、名前は変えない）。
     * 対応する登録用トークンが 1 件も存在しないケースも、設計書に従い期限切れ扱い。
     */
    public function getShowExpiredNoteAttribute(): bool
    {
        if (! in_array($this->status, [self::STATUS_AWAITING_SETUP, self::STATUS_AWAITING_EMAIL], true)) {
            return false;
        }
        // 有効な（未使用・期限内の）トークンが 1 件でもあれば期限切れではない
        return ! (bool) ($this->getAttribute('has_active_email_reg_token') ?? false);
    }

    /**
     * 状態が「初回設定待ち」か（メールアドレス登録用 URL が期限内。2026-11-10 追加）。
     *
     * 初回設定メールの表示（S-0316。要件定義書 6-3-9）を出せるかの判定。会員詳細（S-0305）の［メールが届かないとき］の出し分けと、
     * S-0316 のコントローラの両方で使う（判定を 2 か所に持たない）。「初回設定待ち（期限切れ）」のときは false。
     * show_expired_note を使うため、一覧は withStatusData、単体は loadStatusData() で派生値を先に埋めておくこと
     */
    public function isAwaitingSetupWithinExpiry(): bool
    {
        return $this->status === self::STATUS_AWAITING_SETUP && ! $this->show_expired_note;
    }

    /**
     * 状態バッジの表示用情報（文言と Bootstrap クラス）。
     *
     * 文言は会員の状態名そのもの（6 状態。screen-design.md §2-5「会員状態バッジの 6 状態対応」・S-0305 状態一覧）。
     * 内部のキー（status）は 4 つのままで、awaiting_setup / awaiting_email を show_expired_note で期限内と期限切れに分ける。
     * 一覧・詳細で同じ表示にするため、モデル側にひとつだけ置いてビューから参照する。
     *
     * 2026-11-26 変更：状態名とバッジ文言を 1 対 1 にそろえ、期限切れを独立した状態にした。判定・色は変えない。
     * その前の文言は「未登録」「登録待ち」「登録待ち（初回設定）」「利用中」で、期限切れのときは
     * メールアドレス登録待ち・初回設定待ちのどちらも「登録待ち（期限切れ）」だった。
     */
    public function statusBadge(): array
    {
        $isExpired = $this->show_expired_note;

        $label = match ($this->status) {
            self::STATUS_IN_USE => '利用中',
            self::STATUS_AWAITING_SETUP => $isExpired ? '初回設定待ち（期限切れ）' : '初回設定待ち',
            self::STATUS_AWAITING_EMAIL => $isExpired ? 'メールアドレス登録待ち（期限切れ）' : 'メールアドレス登録待ち',
            self::STATUS_NO_EMAIL => 'メールアドレスなし',
        };

        $class = match (true) {
            $this->status === self::STATUS_IN_USE => 'bg-success',
            $this->status === self::STATUS_NO_EMAIL => 'bg-secondary',
            $isExpired => 'bg-danger',
            default => 'bg-warning text-dark',
        };

        return ['label' => $label, 'class' => $class];
    }
}
