<?php

namespace App\Services\EvaluationDraft;

use App\Models\TraineePersonalityDiagnosisResult;

/**
 * 愛犬性格診断のアドバイスとスタッフ用メモを AI で自動生成する（2026-10-19 変更：呼び名を「下書き」から変えた。2026-10-19 追加。要件定義書 6-16-19、設計書 S-0313「AIで下書き」）。
 *
 * コントローラーはこのインターフェイスだけを使う。実装は GeminiEvaluationDraftGenerator（AppServiceProvider で bind する）。
 * テストではコンテナでこのインターフェイスを差し替える。
 */
interface EvaluationDraftGenerator
{
    /**
     * 下書きを作る。保存はしない。
     *
     * @throws EvaluationDraftFailedException AI の呼び出しに失敗した・返事が空だった
     */
    public function generate(TraineePersonalityDiagnosisResult $result): EvaluationDraft;
}
