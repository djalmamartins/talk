<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Erp\ErpError;
use ConnectTalk\Erp\ErpRegistry;
use ConnectTalk\Erp\HttpContactDirectory;
use ConnectTalk\Realtime\EventBus;
use ConnectTalk\Support\Db;

/**
 * "Cadastrar no ERP" no painel do contato (ADR 0760 do ERP; decisão do Djalma de 01/12/2026: o ERP manda e o Talk
 * guarda cópia). Quem escreveu e não está no ERP se identifica; o atendente escolhe condomínio, unidade e vínculo, o
 * ERP cadastra em nome dele (com as permissões e regras da tela do ERP) e só então o contato fica ligado à pessoa.
 */
final class ContactRegister
{
    public function __construct(private Db $db, private AccessPolicy $policy, private ?ErpRegistry $erp, private ?EventBus $events = null)
    {
    }

    public function available(): bool
    {
        return $this->erp !== null;
    }

    public function condominiums(): array
    {
        return $this->call(fn () => $this->erp->condominiums());
    }

    public function units(int $condominiumId): array
    {
        return $this->call(fn () => $this->erp->units($condominiumId));
    }

    /** @return array{contact_id:int, name:string, erp_person_id:int, erp_snapshot:string} */
    public function register(StaffMember $u, int $convId, array $in, ?string $sessionKey): array
    {
        $conv = $this->db->one('SELECT * FROM talk_conversations WHERE id = ?', [$convId]);
        if (!$conv) {
            throw new DomainError('Conversa não encontrada.', 404);
        }
        if (!$this->policy->canAct($u, $conv)) {
            throw new DomainError('Assuma a conversa para cadastrar o contato.', 403);
        }
        $contact = $this->db->one('SELECT * FROM talk_contacts WHERE id = ?', [(int) $conv['contact_id']]);
        if ($contact['erp_person_id'] !== null) {
            throw new DomainError('Este contato já está no cadastro do ERP.', 409);
        }
        if (!$sessionKey) {
            throw new DomainError('Saia e entre de novo no Talk pelo ERP para cadastrar.', 403);
        }
        $name = trim((string) ($in['name'] ?? ''));
        if (mb_strlen($name) < 3) {
            throw new DomainError('Informe o nome completo da pessoa.');
        }
        $data = array_filter([
            'condominium_id' => (int) ($in['condominium_id'] ?? 0) ?: null,
            'unit_id' => (int) ($in['unit_id'] ?? 0) ?: null,
            'relationship' => (string) ($in['relationship'] ?? ''),
            'name' => mb_substr($name, 0, 160),
            'document' => trim((string) ($in['document'] ?? '')) ?: null,
            'email' => trim((string) ($in['email'] ?? '')) ?: null,
            'phone' => (string) $contact['phone'],
        ], fn ($v) => $v !== null);
        $p = $this->call(fn () => $this->erp->register($sessionKey, $data));
        if ($p === null) {
            throw new DomainError('O ERP não devolveu o cadastro. Confira na tela Proprietários e inquilinos do ERP.', 502);
        }
        $snapshot = json_encode(HttpContactDirectory::details($p), JSON_UNESCAPED_UNICODE);
        $this->db->run('UPDATE talk_contacts SET name = ?, erp_person_id = ?, erp_snapshot = ?, erp_checked_at = NOW() WHERE id = ?',
            [(string) $p['name'], (int) $p['id'], $snapshot, (int) $contact['id']]);
        $this->db->insert('talk_audit_log', ['user_id' => $u->userId, 'action' => 'erp_register_contact', 'target_type' => 'contact',
            'target_id' => (int) $contact['id'], 'details' => json_encode(['erp_person_id' => (int) $p['id']], JSON_UNESCAPED_UNICODE)]);
        $this->events?->publish('conversation.updated', $convId, $conv['sector_id'] !== null ? (int) $conv['sector_id'] : null, null, ['id' => $convId]);
        return ['contact_id' => (int) $contact['id'], 'name' => (string) $p['name'], 'erp_person_id' => (int) $p['id'], 'erp_snapshot' => (string) $snapshot];
    }

    private function call(\Closure $fn): mixed
    {
        if ($this->erp === null) {
            throw new DomainError('O Talk não está ligado ao ERP (ERP_API_URL e ERP_API_TOKEN no .env).', 409);
        }
        try {
            return $fn();
        } catch (ErpError $e) {
            error_log('[talk] cadastro no ERP: ' . $e->getMessage());
            if ($e->status === 403 && ($e->erpMessage === '' || str_contains($e->erpMessage, 'escopo'))) {
                throw new DomainError('O token do Talk no ERP ainda não pode cadastrar. Marque os escopos people.write e condominiums.read em Integrações no ERP.', 403);
            }
            throw new DomainError($e->erpMessage !== '' ? $e->erpMessage : 'O ERP recusou o cadastro (ERP ' . $e->status . ').', $e->status === 403 ? 403 : 422);
        } catch (\RuntimeException $e) {
            error_log('[talk] cadastro no ERP: ' . $e->getMessage());
            throw new DomainError('O Talk não conseguiu falar com o ERP. Tente de novo em instantes.', 502);
        }
    }
}
