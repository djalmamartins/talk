<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Unit;

use ConnectTalk\Service\BotGuard;
use ConnectTalk\Service\DomainError;
use ConnectTalk\Service\PasswordPolicy;
use ConnectTalk\Support\ClientIp;
use PHPUnit\Framework\TestCase;

/** Kit de segurança do ERP aplicado ao Talk (1.27.0): senha, IP real atrás do proxy e trava contra robôs. */
final class SecurityKitTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/talk-guard-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir);
    }

    private function refused(string $password, string $name = 'Ana Lima', string $email = 'ana.lima@connect.com.br', ?PasswordPolicy $p = null): string
    {
        try {
            ($p ?? new PasswordPolicy())->assert($password, $name, $email);
        } catch (DomainError $e) {
            return $e->getMessage();
        }
        $this->fail("senha aceita: $password");
    }

    public function test_regra_de_senha(): void
    {
        (new PasswordPolicy())->assert('Vento#Azul9', 'Ana Lima', 'ana.lima@connect.com.br');
        (new PasswordPolicy())->assert('Mar&Serra/58', 'José', 'jose@x.com');
        $this->addToAssertionCount(2);

        $this->assertSame(PasswordPolicy::MSG_FORMAT, $this->refused('Vento#Az9'), '9 caracteres');
        $this->assertSame(PasswordPolicy::MSG_FORMAT, $this->refused('VentoAzul99'), 'sem símbolo');
        $this->assertSame(PasswordPolicy::MSG_FORMAT, $this->refused('vento#azul9'), 'sem maiúscula');
        $this->assertSame(PasswordPolicy::MSG_FORMAT, $this->refused('Vento#Azul#Lua#Mar#Sol#Rio#Ceu9'), '31 caracteres');
        $this->assertSame(PasswordPolicy::MSG_PREDICTABLE, $this->refused('Lima#Vento9'), 'sobrenome');
        $this->assertSame(PasswordPolicy::MSG_PREDICTABLE, $this->refused('Ána#Vento97'), 'nome com acento');
        $this->assertSame(PasswordPolicy::MSG_PREDICTABLE, $this->refused('Vento#2026x'), 'ano');
        $this->assertSame(PasswordPolicy::MSG_PREDICTABLE, $this->refused('Vento#1234x'), 'sequência');
        $this->assertSame(PasswordPolicy::MSG_PREDICTABLE, $this->refused('Vento#4321x'), 'sequência invertida');
        $this->assertSame(PasswordPolicy::MSG_PREDICTABLE, $this->refused('Qwer#Vento9'), 'teclado');
        $this->assertSame(PasswordPolicy::MSG_PREDICTABLE, $this->refused('Connect#99x'), 'nome do sistema');
        $this->assertSame(PasswordPolicy::MSG_PREDICTABLE, $this->refused('Vento#Talk9'), 'nome do sistema');
        $this->assertSame(PasswordPolicy::MSG_PWNED, $this->refused('Password1!'), 'senha comum');
    }

    public function test_senha_vazada_e_consulta_fora_do_ar(): void
    {
        $leaked = new PasswordPolicy(fn (string $p): ?bool => true);
        $this->assertSame(PasswordPolicy::MSG_PWNED, $this->refused('Vento#Azul9', p: $leaked));
        (new PasswordPolicy(fn (string $p): ?bool => null))->assert('Vento#Azul9', 'Ana', 'ana@x.com'); // fora do ar: passa
        $this->addToAssertionCount(1);
    }

    public function test_ip_real_atras_do_proxy(): void
    {
        // túnel da Cloudflare: o navegador manda um X-Forwarded-For falso; a Cloudflare põe o IP real no fim
        $this->assertSame('200.1.2.3', ClientIp::resolve('172.18.0.5', '6.6.6.6, 200.1.2.3'));
        $this->assertSame('200.1.2.3', ClientIp::resolve('172.18.0.5', '200.1.2.3, 172.18.0.7'), 'Caddy + cloudflared');
        $this->assertSame('203.0.113.9', ClientIp::resolve('203.0.113.9', '6.6.6.6'), 'conexão direta de fora: ignora o cabeçalho');
        $this->assertSame('172.18.0.5', ClientIp::resolve('172.18.0.5', '1.2.3.4, lixo'), 'cabeçalho estragado');
        $this->assertSame('10.0.0.50', ClientIp::resolve('172.18.0.5', '10.0.0.50'), 'rede do escritório');
        $this->assertSame('172.18.0.5', ClientIp::resolve('172.18.0.5', ''));
        $this->assertSame('6.6.6.6', ClientIp::resolve('198.51.100.1', '6.6.6.6', ['198.51.100.0/24']), 'TRUSTED_PROXIES');
        $this->assertTrue(ClientIp::inCidr('fd00::1', 'fc00::/7'));
        $this->assertFalse(ClientIp::inCidr('8.8.8.8', '10.0.0.0/8'));
    }

    public function test_ferramentas_de_ataque_e_robos_de_ia(): void
    {
        $g = new BotGuard($this->dir);
        $this->assertSame([403, 'scanner'], $g->screen('/', 'sqlmap/1.8#stable (https://sqlmap.org)', '1.1.1.1'));
        $this->assertSame([403, 'ai'], $g->screen('/login', 'Mozilla/5.0 (compatible; GPTBot/1.2)', '1.1.1.2'));
        $this->assertSame([403, 'ai'], $g->screen('/', 'Mozilla/5.0 ChatGPT-User/1.0', '1.1.1.2'));
        $this->assertNull($g->screen('/login', 'Mozilla/5.0 (Macintosh) Safari/605', '1.1.1.3'));
        $this->assertNull($g->screen('/api/conversations', 'okhttp/4.12.0', '1.1.1.3'), 'app do celular');
        // webhook da Evolution/Meta e saúde nunca passam pela trava, nem com User-Agent estranho
        $this->assertNull($g->screen('/webhook/3', 'sqlmap', '1.1.1.1'));
        $this->assertNull($g->screen('/health', 'GPTBot', '1.1.1.1'));
        $this->assertNull($g->screen('/events', '', '1.1.1.1'));
    }

    public function test_sondagem_bloqueia_o_ip_por_uma_hora(): void
    {
        $g = new BotGuard($this->dir);
        $now = 3600 * 1000 + 10;
        foreach (['/wp-login.php', '/.env', '/.git/config', '/phpmyadmin/', '/vendor/phpunit/x', '/x.php', '/admin.php'] as $p) {
            $this->assertTrue(BotGuard::isProbe($p), $p);
        }
        foreach (['/', '/login', '/index.php', '/api/conversations', '/assets/app.js', '/media/12', '/envios', '/conexoes'] as $p) {
            $this->assertFalse(BotGuard::isProbe($p), $p);
        }
        for ($i = 1; $i <= 9; $i++) {
            $this->assertSame([404, 'probe'], $g->screen('/wp-login.php', 'curl/8', '5.5.5.5', $now));
        }
        $this->assertNull($g->screen('/login', 'curl/8', '5.5.5.5', $now), '9 pontos: ainda entra');
        $g->screen('/wp-login.php', 'curl/8', '5.5.5.5', $now);
        $this->assertSame([403, 'banned'], $g->screen('/login', 'curl/8', '5.5.5.5', $now), '10 sondagens: bloqueado');
        $this->assertNull($g->screen('/login', 'curl/8', '5.5.5.6', $now), 'outro IP segue');
        $this->assertNull($g->screen('/login', 'curl/8', '5.5.5.5', $now + 3600), 'a hora fechou');
        $this->assertNull($g->screen('/webhook/1', 'curl/8', '5.5.5.5', $now), 'bloqueado não para o webhook');

        $lab = new BotGuard($this->dir . '-lab', true, false); // laboratório: sem contadores
        for ($i = 0; $i < 12; $i++) {
            $lab->screen('/.env', 'curl/8', '7.7.7.7', $now);
        }
        $this->assertNull($lab->screen('/login', 'curl/8', '7.7.7.7', $now));
        @rmdir($this->dir . '-lab');
    }

    public function test_excesso_de_pedidos(): void
    {
        $g = new BotGuard($this->dir, true, true, ['user' => 5, 'form' => 3, 'page' => 4, 'api' => 4, 'ip' => 6]);
        $now = 300 * 5000;
        for ($i = 0; $i < 3; $i++) {
            $this->assertNull($g->rate('/login', 'POST', '9.9.9.9', null, $now));
        }
        $this->assertSame(429, $g->rate('/login', 'POST', '9.9.9.9', null, $now)[0], 'formulário sem login');
        $this->assertNull($g->rate('/login', 'GET', '9.9.9.9', null, $now));
        $this->assertNull($g->rate('/login', 'GET', '9.9.9.9', null, $now));
        $this->assertSame([429, 'ip', 300], $g->rate('/login', 'GET', '9.9.9.9', null, $now + 0), 'teto do IP');
        // logado conta por pessoa: o escritório inteiro no mesmo IP não se atrapalha
        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($g->rate('/api/conversations', 'GET', '9.9.9.9', 'u:1', $now));
            $this->assertNull($g->rate('/api/conversations', 'GET', '9.9.9.9', 'u:2', $now));
        }
        $this->assertSame(429, $g->rate('/api/conversations', 'GET', '9.9.9.9', 'u:1', $now)[0]);
        $this->assertNull($g->rate('/api/conversations', 'GET', '9.9.9.9', 't:7', $now), 'app (token) tem a sua conta');
        $this->assertNull($g->rate('/events', 'GET', '9.9.9.9', 'u:1', $now), 'tempo real fora');
        $this->assertNull($g->rate('/webhook/2', 'POST', '9.9.9.9', null, $now), 'webhook fora');
        $this->assertNull($g->rate('/api/conversations', 'GET', '9.9.9.9', 'u:1', $now + 300), 'janela nova');

        $off = new BotGuard($this->dir, false);
        $this->assertNull($off->screen('/.env', 'sqlmap', '1.1.1.1'));
        $this->assertNull($off->rate('/login', 'POST', '9.9.9.9', null, $now));
    }

    /** Kit, seção 16: teste que varre o código e falha o build. */
    public function test_varredura_do_codigo(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [];
        foreach (['src', 'public', 'views', 'bin', 'bootstrap.php'] as $d) {
            $p = "$root/$d";
            if (is_file($p)) {
                $files[] = $p;
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($p, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if (str_ends_with((string) $f, '.php')) {
                    $files[] = (string) $f;
                }
            }
        }
        $this->assertGreaterThan(50, count($files));
        $bad = [];
        foreach ($files as $f) {
            $rel = substr($f, strlen($root) + 1);
            $code = (string) file_get_contents($f);
            // tira comentários para não acusar texto de documentação
            $code = implode('', array_map(fn ($t) => is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : (is_array($t) ? $t[1] : $t), token_get_all($code)));
            $rules = [
                'eval/unserialize/assert com texto' => '/(?<![\w>:$])(eval|unserialize)\s*\(/i',
                'shell' => '/(?<![\w>:$])(shell_exec|passthru|system|popen|pcntl_exec)\s*\(|(?<![\w>:$_])exec\s*\(/i',
                'SQL com $_GET/$_POST' => '/["\'][^"\']*\b(SELECT|INSERT|UPDATE|DELETE|WHERE)\b[^"\']*["\']\s*\.\s*\$_(GET|POST|REQUEST|COOKIE)|["\'][^"\']*\b(SELECT|INSERT|UPDATE|DELETE|WHERE)\b[^"\']*\{?\$_(GET|POST|REQUEST|COOKIE)/i',
                'filtro que vira entidade na entrada' => '/FILTER_SANITIZE_(STRING|SPECIAL_CHARS|FULL_SPECIAL_CHARS|STRIPPED)/',
                'parse_str' => '/(?<![\w>:$])parse_str\s*\(/i',
            ];
            foreach ($rules as $why => $re) {
                if (preg_match($re, $code)) {
                    $bad[] = "$rel: $why";
                }
            }
            if (preg_match('/(?<![\w>:$])proc_open\s*\(/i', $code) && $rel !== 'src/Media/MediaStore.php') {
                $bad[] = "$rel: proc_open fora do MediaStore (lá é com lista de argumentos, sem shell)";
            }
            if (str_contains($code, '$_FILES') && $rel !== 'public/index.php') {
                $bad[] = "$rel: \$_FILES fora do index.php (todo arquivo passa pelo MediaStore, que confere o tipo real)";
            }
            if (str_starts_with($rel, 'views/') && preg_match('/<script[^>]*>[^<]*json_encode\((?![^)]*JSON_HEX_TAG)/s', $code)) {
                $bad[] = "$rel: JSON dentro de <script> sem JSON_HEX_TAG";
            }
        }
        $this->assertSame([], $bad);
    }
}
