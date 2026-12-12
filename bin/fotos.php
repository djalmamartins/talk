<?php
declare(strict_types=1);

// Foto do perfil do WhatsApp (1.13.0): mostra como está e ajuda a achar por que uma foto não aparece.
//   php bin/fotos.php                  resumo: quantos contatos e grupos já têm foto, quantos falta conferir
//   php bin/fotos.php 5531988887777    pergunta agora a foto desse número à Evolution e diz o que voltou
//   php bin/fotos.php --de-novo        marca todos para conferir de novo (o worker busca aos poucos, 5 a cada 10 s)
// No Pi: cd /home/connect/talk/deploy && sudo docker compose exec app php bin/fotos.php
$app = require __DIR__ . '/../bootstrap.php';
$db = $app['db'];
$arg = (string) ($argv[1] ?? '');

if ($app['env']('PROFILE_PHOTOS', 'on') === 'off') {
    echo "Atenção: PROFILE_PHOTOS=off no .env, o worker não busca fotos. Tire a linha (ou ponha on) e reinicie o worker.\n";
}
$channel = $db->one("SELECT id, name, phone FROM talk_channels WHERE status = 'active' AND kind IN ('qrcode','lab') ORDER BY is_default DESC, id LIMIT 1");
if ($channel === null) {
    fwrite(STDERR, "Nenhum número de QR Code ativo: a foto só vem pelo QR Code (a API oficial da Meta não entrega a foto).\n");
    exit(1);
}

if ($arg === '--de-novo') {
    $n = $db->run('UPDATE talk_contacts SET photo_checked_at = NULL')->rowCount();
    $g = $db->run('UPDATE talk_groups SET photo_checked_at = NULL')->rowCount();
    echo "Marcados para conferir de novo: $n contatos e $g grupos. O worker busca aos poucos (5 de cada a cada 10 s).\n";
    exit(0);
}

if ($arg !== '') {
    $phone = preg_replace('/\D/', '', $arg);
    echo "Perguntando à Evolution pelo número {$channel['name']} ({$channel['phone']})...\n";
    try {
        $gw = $app['gateways']->photosFor((int) $channel['id']);
        $url = null;
        foreach (\ConnectTalk\Service\ProfilePhotos::jids($phone) as $jid) {
            $url = $gw?->profilePictureUrl($jid);
            echo "  $jid: " . ($url === null ? 'sem foto' : 'tem foto') . "\n";
            if ($url !== null) {
                break;
            }
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, 'A Evolution respondeu com erro: ' . $e->getMessage() . "\n");
        exit(1);
    }
    if ($url === null) {
        echo "Sem foto para $phone. Ou a pessoa não tem foto, ou a privacidade dela mostra a foto só para os contatos dela\n"
            . "e o número da Connect não está salvo no celular dela. Nesse caso nem o WhatsApp do celular da Connect vê a foto.\n";
        exit(0);
    }
    echo "A Evolution devolveu a foto: " . substr($url, 0, 60) . "...\n";
    $ct = $db->one('SELECT id FROM talk_contacts WHERE phone = ?', [$phone]);
    if ($ct === null) {
        echo "Esse número ainda não é contato no Talk (a foto aparece quando ele conversar).\n";
        exit(0);
    }
    $app['photos']->refresh('contato', (int) $ct['id'], $phone, (int) $channel['id']);
    $row = $db->one('SELECT photo_path FROM talk_contacts WHERE id = ?', [$ct['id']]);
    echo $row['photo_path'] ? "Foto guardada ({$row['photo_path']}). Recarregue a tela do Talk.\n" : "Não consegui guardar a foto: veja o log do worker.\n";
    exit(0);
}

$c = $db->one('SELECT COUNT(*) total, SUM(photo_path IS NOT NULL) com_foto, SUM(photo_checked_at IS NULL) falta
                 FROM talk_contacts ct WHERE EXISTS (SELECT 1 FROM talk_conversations c WHERE c.contact_id = ct.id)');
$g = $db->one('SELECT COUNT(*) total, SUM(photo_path IS NOT NULL) com_foto, SUM(photo_checked_at IS NULL) falta FROM talk_groups');
printf("Contatos que já conversaram: %d · com foto: %d · ainda não conferidos: %d\n", $c['total'], $c['com_foto'], $c['falta']);
printf("Grupos: %d · com foto: %d · ainda não conferidos: %d\n", $g['total'], $g['com_foto'], $g['falta']);
printf("Busca pelo número: %s (%s)\n", $channel['name'], $channel['phone']);
if ((int) $c['total'] > 0 && (int) $c['falta'] === (int) $c['total']) {
    echo "Nenhum contato foi conferido ainda: o worker está rodando a versão nova? sudo docker compose restart worker\n";
}
