<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

/**
 * Trava contra robôs (kit de segurança do ERP, seção 18), antes de qualquer rota.
 *
 * 1. Ferramentas de ataque pelo User-Agent (sqlmap, nikto, nuclei…): 403.
 * 2. Robôs de IA, os que treinam (GPTBot, ClaudeBot…) e os que buscam a página para uma pessoa (ChatGPT-User…):
 *    403. O Talk não tem site público, então nenhum deles entra em nada.
 * 3. Sondagem (wp-login.php, .env, .git, phpmyadmin, .php solto…): 404 e soma 1 ponto ao IP (scanner soma 5).
 *    10 pontos na mesma hora = IP bloqueado até a hora fechar.
 * 4. Excesso de pedidos em 5 minutos: pessoa logada ou app 1.500 (contados por pessoa/aparelho, não por IP, porque o
 *    escritório inteiro sai pelo mesmo IP); sem login: API 600, formulário 120, página 900 e teto de 3.000 por IP.
 *
 * Ficam fora: /health, /webhook/{canal} (Evolution e Meta), /.well-known e o tempo real (/events). O Talk chama a API
 * do ERP, e não o contrário, então nada aqui toca o ERP. Laboratório: sem contadores (1 e 2 continuam).
 * BOT_GUARD=off desliga tudo (só para teste de carga). Contadores em arquivo, com o IP só em sha256.
 */
final class BotGuard
{
    public const WINDOW = 300;
    public const PROBE_BAN_POINTS = 10;
    public const LIMITS = ['user' => 1500, 'api' => 600, 'form' => 120, 'page' => 900, 'ip' => 3000];

    private const ATTACK_TOOLS = '/sqlmap|nikto|nuclei|wpscan|gobuster|dirbuster|dirb\/|ffuf|feroxbuster|hydra|masscan|zgrab|nmap|'
        . 'acunetix|netsparker|nessus|openvas|w3af|arachni|joomscan|whatweb|wfuzz|commix|xsstrike|jaeles|naabu|katana/i';
    private const AI_BOTS = '/gptbot|chatgpt-user|oai-searchbot|claudebot|claude-user|claude-searchbot|claude-web|anthropic-ai|ccbot|'
        . 'bytespider|meta-externalagent|meta-externalfetcher|facebookbot|google-extended|applebot-extended|perplexitybot|'
        . 'perplexity-user|cohere-ai|cohere-training|diffbot|amazonbot|youbot|timpibot|omgili|imagesiftbot|petalbot|ai2bot|'
        . 'duckassistbot|mistralai-user|novaact/i';
    private const PROBES = '#(^|/)(wp-login\.php|wp-admin|wp-content|wp-includes|wp-json|xmlrpc\.php|phpmyadmin|pma|myadmin|adminer|'
        . '\.env|\.git|\.svn|\.hg|\.aws|\.ssh|\.ds_store|vendor/phpunit|phpunit|cgi-bin|server-status|actuator|boaform|'
        . 'telescope|_ignition|solr|owa|autodiscover|hnap1|config\.json|composer\.(json|lock)|docker-compose|\.htaccess|\.htpasswd)(/|$|\.)#i';

    /** @param array<string,int> $limits */
    public function __construct(private string $dir, private bool $on = true, private bool $counters = true, private array $limits = self::LIMITS)
    {
        $this->limits += self::LIMITS;
    }

    public static function exempt(string $path): bool
    {
        return $path === '/health' || $path === '/events' || str_starts_with($path, '/webhook/') || str_starts_with($path, '/.well-known/');
    }

    /**
     * Antes da sessão: User-Agent, IP bloqueado e sondagem.
     * @return array{0:int, 1:string}|null [status, motivo] ou null = segue
     */
    public function screen(string $path, string $userAgent, string $ip, ?int $now = null): ?array
    {
        if (!$this->on || self::exempt($path)) {
            return null;
        }
        $now ??= time();
        $scanner = $userAgent !== '' && preg_match(self::ATTACK_TOOLS, $userAgent) === 1;
        $probe = self::isProbe($path);
        if ($scanner || $probe) {
            $this->addPoints($ip, $scanner ? 5 : 1, $now);
        }
        if ($scanner) {
            return [403, 'scanner'];
        }
        if ($userAgent !== '' && preg_match(self::AI_BOTS, $userAgent) === 1) {
            return [403, 'ai'];
        }
        if ($this->counters && $this->points($ip, $now) >= self::PROBE_BAN_POINTS) {
            return [403, 'banned'];
        }
        return $probe ? [404, 'probe'] : null;
    }

    /**
     * Depois da sessão: excesso de pedidos. $who = "u:{id}" ou "t:{id}" de quem está logado; null = sem login.
     * @return array{0:int, 1:string, 2:int}|null [429, classe, segundos para a janela virar]
     */
    public function rate(string $path, string $method, string $ip, ?string $who, ?int $now = null): ?array
    {
        if (!$this->on || !$this->counters || self::exempt($path)) {
            return null;
        }
        $now ??= time();
        $window = intdiv($now, self::WINDOW);
        $retry = self::WINDOW - ($now % self::WINDOW);
        if ($who !== null) {
            return $this->hit('user:' . $who, $window) > $this->limits['user'] ? [429, 'user', $retry] : null;
        }
        $class = str_starts_with($path, '/api/') ? 'api' : ($method === 'POST' ? 'form' : 'page');
        $n = $this->hit($class . ':' . $ip, $window);
        $total = $this->hit('ip:' . $ip, $window);
        if ($n > $this->limits[$class]) {
            return [429, $class, $retry];
        }
        return $total > $this->limits['ip'] ? [429, 'ip', $retry] : null;
    }

    public static function isProbe(string $path): bool
    {
        $p = rawurldecode($path);
        if (preg_match(self::PROBES, $p) === 1) {
            return true;
        }
        // o Talk só tem o index.php; qualquer outro .php pedido pela URL é robô procurando falha
        return preg_match('#\.(php\d?|phtml|asp|aspx|jsp|cgi)$#i', $p) === 1 && !preg_match('#^/index\.php$#i', $p);
    }

    private function points(string $ip, int $now): int
    {
        return $this->read($this->file('ban:' . $ip, intdiv($now, 3600)));
    }

    private function addPoints(string $ip, int $n, int $now): void
    {
        if ($this->counters) {
            $this->bump($this->file('ban:' . $ip, intdiv($now, 3600)), $n);
        }
    }

    private function hit(string $bucket, int $window): int
    {
        return $this->bump($this->file($bucket, $window), 1);
    }

    private function file(string $bucket, int $slot): string
    {
        return rtrim($this->dir, '/') . '/' . hash('sha256', $bucket) . '.' . $slot;
    }

    private function read(string $f): int
    {
        $v = @file_get_contents($f);
        return $v === false ? 0 : (int) $v;
    }

    /** soma com trava de arquivo; disco com problema = 0 (não tranca ninguém) */
    private function bump(string $f, int $n): int
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            return 0;
        }
        $h = @fopen($f, 'c+');
        if ($h === false) {
            return 0;
        }
        try {
            flock($h, LOCK_EX);
            $v = (int) stream_get_contents($h) + $n;
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, (string) $v);
            fflush($h);
            flock($h, LOCK_UN);
        } finally {
            fclose($h);
        }
        if (random_int(1, 500) === 1) {
            $this->cleanup();
        }
        return $v;
    }

    /** apaga contadores com mais de 2 horas */
    public function cleanup(): void
    {
        foreach (glob(rtrim($this->dir, '/') . '/*.*') ?: [] as $f) {
            if (@filemtime($f) < time() - 7200) {
                @unlink($f);
            }
        }
    }
}
