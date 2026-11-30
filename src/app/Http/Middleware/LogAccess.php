<?php

namespace App\Http\Middleware;

use App\Http\Controllers\ClientUsageController;
use App\Models\AccessLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * トレーナー操作履歴記録ミドルウェア
 */
class LogAccess
{
    /** ログ対象のルート名と操作名のマッピング */
    private const ACTION_MAP = [
        'clients.show' => 'view_client',
        'clients.store' => 'create_client',
        'clients.update' => 'edit_client',
        'clients.destroy' => 'delete_client',
        'training-records.show' => 'view_training_record',
        'training-records.store' => 'create_training_record',
        'training-records.update' => 'edit_training_record',
        'training-records.destroy' => 'delete_training_record',
        // トレーニー（D-0700、段階①）。参照は view_client に含めるため view_trainee は作らない。
        'trainees.store' => 'create_trainee',
        'trainees.update' => 'edit_trainee',
        'trainees.destroy' => 'delete_trainee',
        // トレーナー用写真の設定・削除（2026-11 追加。要件定義書 6-16-20。target_id はルートの {trainee}）
        'trainee-trainer-photo.store' => 'create_trainee_trainer_photo',
        'trainee-trainer-photo.destroy' => 'delete_trainee_trainer_photo',
        // トレーニー計測値（D-0800、段階②）。参照は view_client に含めるため view_trainee_measurement は作らない。
        'trainee-measurements.store' => 'create_trainee_measurement',
        'trainee-measurements.update' => 'edit_trainee_measurement',
        'trainee-measurements.destroy' => 'delete_trainee_measurement',
        // 愛犬アンケートの案内（DS-1000。2026-10 追加）。対象はトレーニー（target_type='Trainee'、
        // target_id はルートの {trainee}。トークンの行は取消で物理削除されるため）。
        // お客様の回答は記録しない（access_logs.trainer_id が NOT NULL のため。db-schema.md 5-16）
        'trainee-intake-survey-tokens.store' => 'create_trainee_intake_survey_token',
        'trainee-intake-survey-tokens.destroy' => 'delete_trainee_intake_survey_token',
        // 性格診断の案内（DS-1100。2026-10 追加）。愛犬アンケートの案内と同じく、対象はトレーニー
        // （target_type='Trainee'、target_id はルートの {trainee}）。お客様の回答・結果を見たことは記録しない
        // 単独の愛犬性格診断の案内の発行（trainee-personality-diagnosis-tokens.store）は記録しない（2026-10-19 変更：新しく発行しなくなり、
        // 送られても何も作らないため。今までの記録 create_trainee_personality_diagnosis_token の表示は AccessLog に残す）
        'trainee-personality-diagnosis-tokens.destroy' => 'delete_trainee_personality_diagnosis_token',
        // 愛犬アンケート＆愛犬性格診断の案内（2026-10-19 追加）。2 つの案内を作る・消すが、操作は 1 つなので 1 件だけ記録する
        // （単独の 2 つの種類としては記録しない）。対象はトレーニー
        'trainee-combined-survey-tokens.store' => 'create_trainee_combined_survey_token',
        'trainee-combined-survey-tokens.destroy' => 'delete_trainee_combined_survey_token',
        // 性格診断の結果の削除（2026-10 追加）。対象はトレーニー（target_id はルートの {trainee}。結果の id は記録しない）
        'trainee-personality-diagnosis-results.destroy' => 'delete_trainee_personality_diagnosis_result',
        // 愛犬性格診断のアドバイスとスタッフ用メモの［更新］（trainee-personality-diagnosis-results.update）は、ここでは記録しない。
        // 変わった方だけを TraineePersonalityDiagnosisResultController が記録する（edit_…_evaluation・edit_…_staff_memo。2026-10-19 変更：
        // ［更新］を 1 つにまとめたため。その前は update を edit_…_evaluation、PUT …/staff-memo を edit_…_staff_memo としてここで記録していた）。
        // 愛犬性格診断詳細の表示は記録しない（トレーニー詳細を見たことと同じ）。AI の自動生成（evaluation-draft）は保存しないので記録しない
        // アドバイスの公開・公開取消（2026-10-18 追加）。対象はトレーニー（2026-10-18 変更：その前は公開を
        // トレーニング記録の登録〔create_training_record〕として記録していた。公開で記録を作らなくなったため）
        'trainee-personality-diagnosis-results.publish' => 'publish_trainee_personality_diagnosis_evaluation',
        'trainee-personality-diagnosis-results.unpublish' => 'unpublish_trainee_personality_diagnosis_evaluation',
        // 契約（D-0900）・利用（D-1000）。参照は view_client に含めるため view_ 系は作らない。
        'client-contracts.store' => 'create_client_contract',
        'client-contracts.update' => 'edit_client_contract',
        'client-contracts.destroy' => 'delete_client_contract',
        'client-usages.store' => 'create_client_usage',
        'client-usages.update' => 'edit_client_usage',
        'client-usages.destroy' => 'delete_client_usage',
    ];

    /**
     * この要求の中で新しくセッションに載せられていたら、送信が戻された（保存していない）とみなすキー（2026-11 追加。
     * 要件定義書 6-8-9「記録しない送信」）。
     *
     * - errors：入力エラー。FormRequest・$request->validate()・ValidationException・withErrors() は、
     *   どれもエラーの一覧をこのキーでセッションに載せて前の画面に戻す（Laravel 標準）
     * - 利用の保存時の確認（上限・重なり）で戻ったときの注意（ClientUsageController::CONFIRMATION_WARNING_SESSION_KEY。requirements.md 6-17-11）
     * - error：断られた・失敗した送信（2026-11 追加）。ACTION_MAP の操作は、業務上の制約で断ったとき（記録などがある会員の削除、
     *   案内中の案内があるトレーニーへの案内の発行）と、保存に失敗したとき（トレーニング記録の登録・更新の例外、会員削除の外部キー違反）に
     *   だけ error を載せて戻り、成功したときには載せない。そのため error があれば「行わなかった送信」とみなせる。
     *   成功の処理で error を載せる操作を足すときは、この判定に当たらないようにすること
     */
    private const RETURNED_FLASH_KEYS = [
        'errors',
        ClientUsageController::CONFIRMATION_WARNING_SESSION_KEY,
        'error',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (auth()->check() && $request->route() && ! $this->wasNotPerformed($request, $response)) {
            $this->logAccess($request);
        }

        return $response;
    }

    /**
     * 実際には行わなかった操作か（2026-11 追加。要件定義書 6-8-9「記録しない送信」）。行わなかった操作は記録しない（実際に行った操作だけを記録する）。
     *
     * 次のどちらかなら、行わなかったとみなす：
     * 1. 返事のステータスが 400 以上（2026-11 変更：その前は 422 だけ）。権限・IP 制限で断った 403（PractitionersMiddleware・
     *    CheckIpRestriction はこのミドルウェアより内側で動く）、コントローラーの abort() で断った 403・404・409、JSON の入力エラーの 422、
     *    処理の途中の例外の 500 など。500 の中身は Laravel のエラーログ（laravel.log）に残る。
     *    なお、対象がない 404（ルートモデルバインディング）・CSRF の 419・ログインしていないときは、このミドルウェアより外側で返るので、ここまで来ない
     * 2. 入力エラー・確認・断り・失敗で、フラッシュを載せて 302 で戻った送信。この要求の中で新しくセッションに載せられたキー
     *    （`_flash.new`。次の要求で読むために、この要求で flash したもの）に RETURNED_FLASH_KEYS があるかで見る。
     *    前の要求から引き継いだもの（`_flash.old`）は見ない。302 はステータスでは見分けられないため、こちらで見る
     *
     * その前は、レスポンスを見ずに記録していたため、入力エラーで戻った送信も「登録」「編集」などとして記録されていた
     */
    private function wasNotPerformed(Request $request, Response $response): bool
    {
        if ($response->getStatusCode() >= 400) {
            return true;
        }

        if (! $request->hasSession()) {
            return false;
        }

        $flashed = (array) $request->session()->get('_flash.new', []);

        return array_intersect(self::RETURNED_FLASH_KEYS, $flashed) !== [];
    }

    private function logAccess(Request $request): void
    {
        $routeName = $request->route()->getName();
        if (!$routeName) {
            return;
        }

        $action = self::ACTION_MAP[$routeName] ?? null;
        if (!$action) {
            return;
        }

        // 対象IDを取得
        $targetType = null;
        $targetId = null;

        // より限定的な条件を先に判定する必要がある：
        //   'create_trainee_measurement' は 'trainee' も含むため、
        //   trainee_measurement を先に判定しないと trainee の分岐に落ちる。
        if (str_contains($action, 'trainee_measurement')) {
            $targetType = 'TraineeMeasurement';
            // store のとき URL パラメータは `trainee`（親）で、
            // update / destroy のときは `measurement`。store 時点では作成した
            // レコードのIDを取れないため（ミドルウェアはレスポンス後に動く）、
            // target_id は null にする（既存の create_training_record などと同じ扱い）。
            $param = $request->route('measurement');
            $targetId = is_object($param) ? $param->id : $param;
        } elseif (str_contains($action, 'trainee')) {
            $targetType = 'Trainee';
            $param = $request->route('trainee');
            $targetId = is_object($param) ? $param->id : $param;
        } elseif (str_contains($action, 'client_contract')) {
            // 'create_client_contract' などは 'client' も含むため、会員（client）の判定より前に置く。
            // store のとき URL パラメータは `client`（親）で、作成したレコードの ID は取れないため
            // target_id は null にする（計測値の store と同じ扱い）。
            $targetType = 'ClientContract';
            $param = $request->route('contract');
            $targetId = is_object($param) ? $param->id : $param;
        } elseif (str_contains($action, 'client_usage')) {
            // 同上（会員の判定より前に置く）
            $targetType = 'ClientUsage';
            $param = $request->route('usage');
            $targetId = is_object($param) ? $param->id : $param;
        } elseif (str_contains($action, 'client')) {
            $targetType = 'Client';
            $param = $request->route('client');
            $targetId = is_object($param) ? $param->id : $param;
        } elseif (str_contains($action, 'training_record')) {
            $targetType = 'TrainingRecord';
            $param = $request->route('training_record') ?? $request->route('trainingRecord');
            $targetId = is_object($param) ? $param->id : $param;
        }

        AccessLog::create([
            'trainer_id' => auth()->id(),
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'ip_address' => $request->ip(),
            'user_agent' => substr($request->userAgent() ?? '', 0, 500),
        ]);
    }
}
