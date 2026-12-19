<?php

namespace App\Support;

/**
 * 会員側のアプリの名前（ホーム画面・デスクトップのアイコン名。2026-12-19 追加。設計書 architecture.md 3-2・api-design.md 4-1-15）。
 *
 * Web アプリマニフェスト（GET /manifest-client.json）の name・short_name と、会員側の <head> の
 * <meta name="apple-mobile-web-app-title">（iOS）に、同じ値を出すために 1 か所にまとめる。
 *
 * - config('app.client_portal_name')（.env の CLIENT_PORTAL_NAME）を使う
 * - 空（未設定・空文字・空白だけ）のときは「トレーニング記録」。マニフェストの name は空にできないため。
 *   config('app.client_portal_name', 'トレーニング記録') の第 2 引数はキーがないときしか効かず、
 *   .env に空で書くと空文字になるので、ここで空文字も既定値にそろえる
 */
class ClientPortalBranding
{
    /** 設定値が空のときの名前（config/app.php の既定値・今までのマニフェストの値と同じ） */
    public const DEFAULT_APP_NAME = 'トレーニング記録';

    public static function appName(): string
    {
        $name = config('app.client_portal_name');

        if (! is_string($name) || trim($name) === '') {
            return self::DEFAULT_APP_NAME;
        }

        return $name;
    }
}
