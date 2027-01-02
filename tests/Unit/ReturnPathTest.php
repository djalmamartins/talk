<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Unit;

use ConnectTalk\Support\ReturnPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Link aberto sem login: depois de entrar, volta para a tela pedida e nunca para fora do Talk. */
final class ReturnPathTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    public function testComesBackOnceToTheScreenAsked(): void
    {
        self::assertSame('/login?volta=%2Fatendimentos%3Fc%3D12%26aba%3Dminhas', ReturnPath::login('/atendimentos?c=12&aba=minhas'));
        ReturnPath::remember('/atendimentos?c=12&aba=minhas');
        self::assertSame('/atendimentos?c=12&aba=minhas', ReturnPath::take());
        self::assertSame('/', ReturnPath::take());
        ReturnPath::remember('/?c=7'); // link antigo do ERP
        self::assertSame('/?c=7', ReturnPath::take());
    }

    public function testLoginOpenedDirectlyForgetsTheOldRequest(): void
    {
        ReturnPath::remember('/painel');
        ReturnPath::remember(null);
        self::assertSame('/', ReturnPath::take());
    }

    public function testOldRequestExpires(): void
    {
        $_SESSION[ReturnPath::KEY] = ['to' => '/painel', 'at' => time() - 1801];
        self::assertSame('/', ReturnPath::take());
    }

    #[DataProvider('refused')]
    public function testRefusesAnythingThatIsNotAScreen(mixed $uri): void
    {
        ReturnPath::remember($uri);
        self::assertSame('/', ReturnPath::take());
        if (is_string($uri)) {
            self::assertSame('/login', ReturnPath::login($uri));
        }
    }

    public static function refused(): array
    {
        return array_map(static fn ($u) => [$u], ['', '/', '//site.com', 'https://site.com/painel', '/\\site.com', "/painel\r\nX: 1",
            "/painel\n", '/login', '/logout', '/api/me', '/media/1', '/ambiente/erp', '/painel/../api/me', '/painel?a=\\b', '/nao-existe', ['/painel']]);
    }
}
