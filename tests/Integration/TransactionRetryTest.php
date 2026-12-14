<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

/**
 * Deadlock na entrada de mensagens (teste de carga de 13/12/2026): a transação tenta de novo, do zero.
 * O caso real (contatos novos chegando juntos, em conexões diferentes) é conferido pelo bin/teste-carga.php
 * (degraus de 15 a 60 mensagens por segundo, tools/carga/rodar.sh ESCADA=1).
 */
final class TransactionRetryTest extends DbTestCase
{
    private static function deadlock(): \PDOException
    {
        $e = new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found');
        $e->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];
        return $e;
    }

    public function testDeadlockRunsAgainFromScratch(): void
    {
        $calls = 0;
        $id = $this->db->transactionRetrying(function () use (&$calls) {
            $calls++;
            $id = $this->db->insert('talk_contacts', ['phone' => '5500900007001', 'name' => "tentativa $calls"]);
            if ($calls === 1) {
                throw self::deadlock();
            }
            return $id;
        });
        $this->assertSame(2, $calls);
        $rows = $this->db->all("SELECT id, name FROM talk_contacts WHERE phone = '5500900007001'");
        $this->assertCount(1, $rows, 'a primeira tentativa foi desfeita');
        $this->assertSame('tentativa 2', $rows[0]['name']);
        $this->assertSame($id, (int) $rows[0]['id']);
    }

    public function testGivesUpAfterTheLastTry(): void
    {
        $calls = 0;
        try {
            $this->db->transactionRetrying(function () use (&$calls) {
                $calls++;
                throw self::deadlock();
            }, 3);
            $this->fail('devia desistir');
        } catch (\PDOException $e) {
            $this->assertSame(3, $calls);
        }
    }

    public function testOtherErrorsAreNotRetried(): void
    {
        $calls = 0;
        try {
            $this->db->transactionRetrying(function () use (&$calls) {
                $calls++;
                $this->db->run('SELECT * FROM tabela_que_nao_existe');
            });
            $this->fail('devia dar erro');
        } catch (\PDOException $e) {
            $this->assertSame(1, $calls);
        }
    }

    public function testInsideAnotherTransactionTheOuterOneDecides(): void
    {
        $calls = 0;
        $this->expectException(\PDOException::class);
        $this->db->transaction(function () use (&$calls) {
            $this->db->transactionRetrying(function () use (&$calls) {
                $calls++;
                throw self::deadlock();
            });
        });
        $this->assertSame(1, $calls);
    }
}
