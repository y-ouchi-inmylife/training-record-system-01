<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Support\ClientPortalBranding;
use Illuminate\Http\JsonResponse;

/**
 * 会員側の Web アプリマニフェスト（GET /manifest-client.json。2026-12-19 追加。設計書 api-design.md 4-1-15）。
 *
 * ホーム画面・デスクトップに追加したときのアイコン名を、お客様ごとの値をリポジトリに直書きせずに
 * .env の CLIENT_PORTAL_NAME から作るため、静的ファイル（public/manifest-client.json）からルートに変えた。
 * name・short_name 以外は、静的ファイルだったときの値のまま。
 *
 * ルートでは web のミドルウェアを外している（routes/web.php）。ブラウザは Cookie なしでマニフェストを
 * 読むことが多く、セッションを始めると読まれるたびにセッションの行と Cookie ができてしまうため。
 */
class ManifestController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $name = ClientPortalBranding::appName();

        return response()->json(
            [
                'name' => $name,
                'short_name' => $name,
                'start_url' => '/client-portal/dashboard',
                'display' => 'standalone',
                'background_color' => '#FAF7F0',
                'theme_color' => '#162D66',
                'icons' => [
                    ['src' => '/icons/icon-client-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
                    ['src' => '/icons/icon-client-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
                ],
            ],
            200,
            // JsonResponse は Content-Type が指定されていれば application/json で上書きしない
            ['Content-Type' => 'application/manifest+json'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }
}
