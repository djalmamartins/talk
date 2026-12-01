<?php
declare(strict_types=1);

namespace ConnectTalk\Erp;

/**
 * Cadastro de pessoas no ERP pelo Talk (ADR 0746 do ERP): o ERP é a fonte; o Talk grava lá primeiro, em nome do
 * atendente (chave de sessão do login, ADR 0745), e só depois guarda a cópia no contato.
 *   GET  /talk/condominiums, /talk/condominiums/{id}/units   (escopo condominiums.read)
 *   POST /talk/residents                                      (escopo people.write)
 */
final class ErpRegistry
{
    public function __construct(private ErpApi $api)
    {
    }

    /** @return list<array{id:int, name:string}> */
    public function condominiums(): array
    {
        $out = [];
        for ($page = 1; $page <= 10; $page++) {
            $r = $this->api->call('GET', '/talk/condominiums?page=' . $page);
            foreach ((array) ($r['data']['data'] ?? []) as $c) {
                $out[] = ['id' => (int) ($c['id'] ?? 0), 'name' => (string) ($c['name'] ?? '')];
            }
            if (!self::more($r, $page)) {
                break;
            }
        }
        return $out;
    }

    /** @return list<array{id:int, label:string}> */
    public function units(int $condominiumId): array
    {
        $out = [];
        for ($page = 1; $page <= 20; $page++) {
            $r = $this->api->call('GET', '/talk/condominiums/' . $condominiumId . '/units?page=' . $page);
            if ($r['status'] === 404) {
                return [];
            }
            foreach ((array) ($r['data']['data'] ?? []) as $u) {
                $out[] = ['id' => (int) ($u['id'] ?? 0), 'label' => (string) ($u['label'] ?? '')];
            }
            if (!self::more($r, $page)) {
                break;
            }
        }
        return $out;
    }

    /** Pessoa no formato de GET /talk/people. Erro do ERP sobe como ErpError (com a mensagem dele). */
    public function register(string $sessionKey, array $data): ?array
    {
        $r = $this->api->call('POST', '/talk/residents', ['session_key' => $sessionKey] + $data);
        $p = $r['data']['data'] ?? null;
        return is_array($p) && !empty($p['id']) ? $p : null;
    }

    private static function more(array $r, int $page): bool
    {
        $meta = $r['data']['meta'] ?? [];
        return isset($meta['total'], $meta['per_page']) && $page * (int) $meta['per_page'] < (int) $meta['total'];
    }
}
