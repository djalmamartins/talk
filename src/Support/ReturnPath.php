<?php
declare(strict_types=1);

namespace ConnectTalk\Support;

/**
 * Link de uma tela aberto sem login (Djalma, 02/01/2027): a pessoa entra e volta para a tela que pediu.
 * A tela vai em /login?volta=… e fica na sessão até o login terminar (também quando ele passa pelo ERP). Só valem as
 * telas da lista: o link de entrada nunca leva a outro site. Login aberto direto, sem "volta", leva à página inicial.
 */
final class ReturnPath
{
    public const KEY = 'volta';
    private const TTL = 1800;
    private const SCREENS = '#^/(?:atendimentos|fila|grupos|contatos|agendamentos|envios|configuracoes|equipe|conexoes|painel|servico)?$#D';

    /** Endereço do login para quem abriu $uri sem sessão. */
    public static function login(string $uri): string
    {
        $to = self::screen($uri);
        return $to === null ? '/login' : '/login?' . self::KEY . '=' . rawurlencode($to);
    }

    /** Tela de login aberta: guarda o destino, ou esquece o antigo. */
    public static function remember(mixed $uri): void
    {
        unset($_SESSION[self::KEY]);
        $to = is_string($uri) ? self::screen($uri) : null;
        if ($to !== null) {
            $_SESSION[self::KEY] = ['to' => $to, 'at' => time()];
        }
    }

    /** Destino guardado, usado uma vez só. */
    public static function take(): string
    {
        $saved = $_SESSION[self::KEY] ?? null;
        unset($_SESSION[self::KEY]);
        $fresh = is_array($saved) && time() - (int) ($saved['at'] ?? 0) <= self::TTL;
        return ($fresh ? self::screen((string) ($saved['to'] ?? '')) : null) ?? '/';
    }

    /** A tela pedida, ou null quando não é uma tela do Talk (ou é só a página inicial). */
    public static function screen(string $uri): ?string
    {
        if (strlen($uri) > 500 || preg_match('#^(/[a-z]*)/?(?:\?([\x21-\x7E]*))?$#D', $uri, $m) !== 1 || str_contains($uri, '\\')) {
            return null;
        }
        $query = $m[2] ?? '';
        if (preg_match(self::SCREENS, $m[1]) !== 1 || ($m[1] === '/' && $query === '')) {
            return null;
        }
        return $m[1] . ($query === '' ? '' : '?' . $query);
    }
}
