<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * 会員側の Web アプリマニフェスト（GET /manifest-client.json。2026-12-19 追加。設計書 api-design.md 4-1-15）と、
 * 会員側の <head> の apple-mobile-web-app-title。
 *
 * テストでは会員側のホスト（CLIENT_HOST）が phpunit.xml で空なので、ホストではなくパスで開く。
 */
class ClientManifestTest extends TestCase
{
    public function test_マニフェストを_application_manifest_json_で返す(): void
    {
        $response = $this->get('/manifest-client.json');

        $response->assertOk();
        $this->assertSame('application/manifest+json', $response->headers->get('Content-Type'));
    }

    public function test_名前は設定値から作る(): void
    {
        config(['app.client_portal_name' => 'テスト ドッグ スクール']);

        $response = $this->get('/manifest-client.json')->assertOk();

        $this->assertSame('テスト ドッグ スクール', $response->json('name'));
        $this->assertSame('テスト ドッグ スクール', $response->json('short_name'));
        // 日本語・スラッシュをエスケープしない
        $this->assertStringContainsString('"name":"テスト ドッグ スクール"', $response->getContent());
        $this->assertStringContainsString('"start_url":"/client-portal/dashboard"', $response->getContent());
    }

    public function test_設定値が空文字なら名前はトレーニング記録(): void
    {
        config(['app.client_portal_name' => '']);

        $response = $this->get('/manifest-client.json')->assertOk();

        $this->assertSame('トレーニング記録', $response->json('name'));
        $this->assertSame('トレーニング記録', $response->json('short_name'));
    }

    public function test_名前以外は静的ファイルだったときの値のまま(): void
    {
        $response = $this->get('/manifest-client.json')->assertOk();

        $this->assertSame('/client-portal/dashboard', $response->json('start_url'));
        $this->assertSame('standalone', $response->json('display'));
        $this->assertSame('#FAF7F0', $response->json('background_color'));
        $this->assertSame('#162D66', $response->json('theme_color'));
        $this->assertSame([
            ['src' => '/icons/icon-client-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
            ['src' => '/icons/icon-client-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
        ], $response->json('icons'));
    }

    public function test_セッションを始めず_cookie_を付けない(): void
    {
        $response = $this->get('/manifest-client.json')->assertOk();

        $this->assertFalse($response->headers->has('Set-Cookie'));
        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_静的ファイルを置いていない(): void
    {
        // ファイルがあると nginx・Herd がそちらを先に返し、ルートに届かない（public/icons/README.md）
        $this->assertFileDoesNotExist(public_path('manifest-client.json'));
    }

    public function test_ログイン前の画面にアイコン名の_meta_が出る(): void
    {
        config(['app.client_portal_name' => 'Mirai Dog Wellness']);

        // パスワード再設定の申し込み（S-1407）は layouts.client-public を使う
        $this->get('/client-portal/password-reset')
            ->assertOk()
            ->assertSee('<meta name="apple-mobile-web-app-title" content="Mirai Dog Wellness">', false)
            ->assertSee('<link rel="manifest" href="/manifest-client.json">', false);
    }

    public function test_ログイン画面にもアイコン名の_meta_が出て空なら既定値(): void
    {
        config(['app.client_portal_name' => '']);

        // ログイン画面（S-1401）は layouts.client を使う
        $this->get('/client-portal/login')
            ->assertOk()
            ->assertSee('<meta name="apple-mobile-web-app-title" content="トレーニング記録">', false);
    }
}
