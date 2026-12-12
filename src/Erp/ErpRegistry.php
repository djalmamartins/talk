<?php
declare(strict_types=1);

namespace ConnectTalk\Erp;

/**
 * Cadastro de pessoas no ERP pelo Talk (ADR 0760 do ERP): o ERP é a fonte; o Talk grava lá primeiro, em nome do
 * atendente (chave de sessão do login, ADR 0759), e só depois guarda a cópia no contato.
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

    /**
     * Enquetes dos grupos guardadas como prova da assembleia (ADR 0825 do ERP, escopo polls.write).
     * @return list<array{id:int, title:string, status:string, first_call_at:string, items:list<array{id:int, position:int, title:string}>}>
     */
    public function assemblies(int $condominiumId): array
    {
        $r = $this->api->call('GET', '/talk/condominiums/' . $condominiumId . '/assemblies');
        return $r['status'] === 404 ? [] : array_values((array) ($r['data']['data'] ?? []));
    }

    /** @return int id da enquete no ERP */
    public function registerPoll(array $poll): int
    {
        $r = $this->api->call('POST', '/talk/polls', $poll);
        if ($r['status'] === 404) {
            throw new ErpError(404, (string) ($r['data']['error']['message'] ?? 'Assembleia não encontrada.'), 'ERP: assembleia ou condomínio não encontrado');
        }
        return (int) ($r['data']['data']['id'] ?? 0);
    }

    /** @param list<array> $votes @return array{received:int, duplicates:int} */
    public function pollVotes(int $talkPollId, array $votes): array
    {
        $r = $this->api->call('POST', '/talk/polls/' . $talkPollId . '/votes', ['votes' => $votes]);
        if ($r['status'] === 404) {
            throw new ErpError(404, 'Enquete não registrada no ERP.', 'ERP: enquete não registrada');
        }
        return ['received' => (int) ($r['data']['data']['received'] ?? 0), 'duplicates' => (int) ($r['data']['data']['duplicates'] ?? 0)];
    }

    /**
     * Pessoas cadastradas há pouco no condomínio, com telefone (ADR 0836 do ERP, escopo people.read), para sugerir o
     * convite do grupo. @return list<array{id:int, name:string, phone:string, relationship:string, unit:?string, registered_at:string}>
     */
    public function newResidents(int $condominiumId, int $days = 30): array
    {
        $r = $this->api->call('GET', '/talk/condominiums/' . $condominiumId . '/new-residents?days=' . max(1, min(180, $days)));
        return $r['status'] === 404 ? [] : array_values(array_filter((array) ($r['data']['data'] ?? []), 'is_array'));
    }
}
