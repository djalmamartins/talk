<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

/**
 * Regra de senha do kit de segurança do ERP (seção 5), para a senha própria do Talk (TALK_LOGIN=senha e laboratório).
 * Com o login pelo ERP a senha é a do ERP, e quem confere é o ERP.
 *
 * - 10 a 30 caracteres, com maiúscula, minúscula, número e caractere especial;
 * - sem nome/sobrenome, parte do e-mail antes do @, nome do sistema (Connect, Talk), ano 19xx/20xx, sequências
 *   (1234, abcd, qwer e invertidas) nem um caractere repetido;
 * - fora da lista curta de senhas comuns e dos vazamentos públicos (Have I Been Pwned por k-anonimato: só os 5
 *   primeiros caracteres do SHA-1 saem do servidor; fora do ar = passa, para não trancar ninguém).
 * Só vale para senha nova: o login continua aceitando a senha antiga.
 */
final class PasswordPolicy
{
    public const MIN = 10;
    public const MAX = 30;

    public const MSG_FORMAT = 'A senha precisa ter de 10 a 30 caracteres, com letra maiúscula, letra minúscula, número e caractere especial (como @ # $ % ! _ - ? /).';
    public const MSG_PREDICTABLE = 'A senha não pode ter o seu nome, o seu e-mail, a palavra Connect ou Talk, um ano (como 2026) nem sequências como 1234, abcd ou qwer.';
    public const MSG_PWNED = 'Esta senha aparece em vazamentos de dados na internet e é das primeiras que os robôs testam. Escolha outra.';

    /** palavras do sistema e do negócio que não podem estar na senha */
    private const SYSTEM_WORDS = ['connect', 'talk', 'condominio', 'whatsapp'];
    private const COMMON = ['password', 'senha', 'qwerty', 'admin', 'welcome', 'iloveyou', 'letmein', 'monkey', 'dragon',
        'master', 'trocar', 'mudar', 'brasil', 'flamengo', 'corinthians', 'palmeiras', 'gremio', 'cruzeiro', 'atletico'];
    private const ROWS = ['abcdefghijklmnopqrstuvwxyz', '0123456789', 'qwertyuiop', 'asdfghjkl', 'zxcvbnm'];

    /** @param (\Closure(string):?bool)|null $pwned devolve true = vazada, false = não, null = não deu para saber */
    public function __construct(private ?\Closure $pwned = null)
    {
    }

    /** Liga a consulta ao Have I Been Pwned (PASSWORD_PWNED_CHECK=off desliga, como nos testes). */
    public static function withPwnedCheck(bool $on): self
    {
        return new self($on ? static fn (string $p): ?bool => self::pwnedOnline($p) : null);
    }

    /** @throws DomainError com a mensagem pronta para a tela */
    public function assert(string $password, string $name = '', string $email = ''): void
    {
        $len = mb_strlen($password);
        if ($len < self::MIN || $len > self::MAX || !preg_match('/\p{Lu}/u', $password) || !preg_match('/\p{Ll}/u', $password)
            || !preg_match('/\d/', $password) || !preg_match('/[^\p{L}\d]/u', $password)) {
            throw new DomainError(self::MSG_FORMAT);
        }
        $low = mb_strtolower(self::fold($password));
        if (self::predictable($low, $name, $email)) {
            throw new DomainError(self::MSG_PREDICTABLE);
        }
        foreach (self::COMMON as $w) {
            if (str_contains($low, $w)) {
                throw new DomainError(self::MSG_PWNED);
            }
        }
        if ($this->pwned !== null && ($this->pwned)($password) === true) {
            throw new DomainError(self::MSG_PWNED);
        }
    }

    private static function predictable(string $low, string $name, string $email): bool
    {
        if (preg_match('/^(.)\1+$/u', $low) || preg_match('/(19|20)\d\d/', $low)) {
            return true;
        }
        $words = self::SYSTEM_WORDS;
        foreach (preg_split('/[\s.\-_]+/u', mb_strtolower(self::fold($name))) ?: [] as $w) {
            mb_strlen($w) >= 3 && $words[] = $w;
        }
        $local = mb_strtolower(self::fold((string) strstr($email, '@', true)));
        if (mb_strlen($local) >= 3) {
            $words[] = $local;
            foreach (preg_split('/[.\-_+\d]+/u', $local) ?: [] as $w) {
                mb_strlen($w) >= 3 && $words[] = $w;
            }
        }
        foreach (array_unique($words) as $w) {
            if (str_contains($low, $w)) {
                return true;
            }
        }
        foreach (self::ROWS as $row) {
            foreach ([$row, strrev($row)] as $r) {
                for ($i = 0; $i + 4 <= strlen($r); $i++) {
                    if (str_contains($low, substr($r, $i, 4))) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /** "João" e "joao" contam igual na conferência de nome */
    private static function fold(string $s): string
    {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        return $t === false || $t === '' ? $s : $t;
    }

    /** k-anonimato: manda só os 5 primeiros caracteres do SHA-1; 3 s no máximo; erro = null (não tranca). */
    public static function pwnedOnline(string $password): ?bool
    {
        $sha = strtoupper(sha1($password));
        $ch = curl_init('https://api.pwnedpasswords.com/range/' . substr($sha, 0, 5));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3, CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_HTTPHEADER => ['Add-Padding: true', 'User-Agent: connect-talk']]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($body) || $status !== 200) {
            error_log('[talk] consulta de senha vazada fora do ar (HTTP ' . $status . '); senha aceita');
            return null;
        }
        $suffix = substr($sha, 5);
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            [$h, $n] = array_pad(explode(':', trim($line)), 2, '0');
            if ($h === $suffix && (int) $n > 0) {
                return true;
            }
        }
        return false;
    }
}
