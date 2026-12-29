<?php
declare(strict_types=1);

namespace ConnectTalk\Support;

/**
 * IP do cliente atrás do proxy (kit de segurança do ERP, seção 7a).
 *
 * Antes (até 1.26.0) o Talk usava o PRIMEIRO IP do X-Forwarded-For. Pelo túnel da Cloudflare esse primeiro IP é o que
 * o próprio navegador mandou no cabeçalho (a Cloudflare só acrescenta o IP real no fim), então qualquer um trocava de
 * "IP" a cada tentativa e driblava o limite de login. Agora:
 * - o cabeçalho só vale quando a conexão vem de um proxy confiável (TRUSTED_PROXIES; vazio = endereços internos:
 *   127.0.0.0/8, 10/8, 172.16/12, 192.168/16, ::1, fc00::/7, que é a rede do Docker onde ficam o Caddy e o cloudflared);
 * - lido da direita para a esquerda, vale o primeiro IP que não é de proxy confiável.
 */
final class ClientIp
{
    private const PRIVATE = ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '169.254.0.0/16', '::1/128', 'fc00::/7', 'fe80::/10'];

    /** @param list<string> $trusted CIDRs ou IPs; vazio = endereços internos */
    public static function resolve(string $remote, string $forwardedFor, array $trusted = []): string
    {
        $trusted = $trusted ?: self::PRIVATE;
        if (!filter_var($remote, FILTER_VALIDATE_IP) || !self::inAny($remote, $trusted) || trim($forwardedFor) === '') {
            return $remote;
        }
        $hops = array_reverse(array_map('trim', explode(',', $forwardedFor)));
        foreach ($hops as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                return $remote; // cabeçalho estragado: fica com a conexão
            }
            if (!self::inAny($ip, $trusted)) {
                return $ip;
            }
        }
        return $hops[0]; // todos internos (rede do escritório): o mais perto, que um proxy confiável escreveu
    }

    /** @return list<string> */
    public static function parseList(string $csv): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $csv)), fn ($c) => $c !== ''));
    }

    /** @param list<string> $cidrs */
    public static function inAny(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $c) {
            if (self::inCidr($ip, $c)) {
                return true;
            }
        }
        return false;
    }

    public static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        $a = @inet_pton($ip);
        $b = @inet_pton((string) $net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = $bits === null ? strlen($a) * 8 : (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = chr((0xFF << (8 - $rest)) & 0xFF);
        return (($a[$bytes] & $mask) === ($b[$bytes] & $mask));
    }
}
