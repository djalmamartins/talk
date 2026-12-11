<?php
declare(strict_types=1);

namespace ConnectTalk\Media;

use ConnectTalk\Service\DomainError;

/**
 * Guarda os arquivos das conversas fora da pasta pública (storage/media/AAAA/MM/<aleatório>.<ext>).
 * Só aceita os tipos que o WhatsApp entrega; o tipo é conferido pelo conteúdo, não pelo nome.
 * Quem baixa passa pelo /media/{id}, que confere o acesso à conversa.
 */
final class MediaStore
{
    /** mime => [extensão, tipo da mensagem] */
    public const ALLOWED = [
        'image/jpeg' => ['jpg', 'image'], 'image/png' => ['png', 'image'], 'image/webp' => ['webp', 'image'],
        'audio/ogg' => ['ogg', 'audio'], 'audio/mpeg' => ['mp3', 'audio'], 'audio/mp4' => ['m4a', 'audio'],
        'audio/aac' => ['aac', 'audio'], 'audio/amr' => ['amr', 'audio'], 'audio/webm' => ['weba', 'audio'],
        'video/mp4' => ['mp4', 'video'], 'video/3gpp' => ['3gp', 'video'],
        'application/pdf' => ['pdf', 'document'],
        'application/msword' => ['doc', 'document'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx', 'document'],
        'application/vnd.ms-excel' => ['xls', 'document'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx', 'document'],
        'text/plain' => ['txt', 'document'], 'text/csv' => ['csv', 'document'],
    ];
    public const MAX_BYTES = 16 * 1024 * 1024; // limite do WhatsApp para mídia (documento vai até 100 MB, mas 16 MB basta)

    /** Áudios que o iPhone não toca (o AVPlayer não abre Ogg/Opus, WebM nem AMR); o app pede uma cópia em M4A. */
    public const NEEDS_M4A = ['audio/ogg', 'audio/webm', 'audio/amr'];

    /** @param string $ffmpeg caminho do ffmpeg; vazio desliga a conversão */
    public function __construct(private string $root, private string $ffmpeg = 'ffmpeg')
    {
    }

    /**
     * Cópia em M4A (AAC) de um áudio guardado, para o app do iPhone. Fica ao lado do original (<arquivo>.m4a) e é
     * feita uma vez só. Devolve null quando o tipo já toca no iPhone; erro quando não há ffmpeg ou a conversão falha.
     */
    public function m4a(string $abs, string $mime): ?string
    {
        if (!in_array($mime, self::NEEDS_M4A, true)) {
            return null;
        }
        $out = $abs . '.m4a';
        if (is_file($out) && filesize($out) > 0) {
            return $out;
        }
        if ($this->ffmpeg === '') {
            throw new DomainError('Este áudio só toca pela web.', 415);
        }
        $tmp = $abs . '.' . bin2hex(random_bytes(4)) . '.tmp.m4a';
        // sem shell: argumentos em lista; -vn tira capa/vídeo; mono 64 kbps basta para voz
        $cmd = [$this->ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-i', $abs, '-vn', '-ac', '1',
            '-c:a', 'aac', '-b:a', '64k', '-movflags', '+faststart', '-f', 'mp4', $tmp];
        $proc = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new DomainError('Este áudio só toca pela web.', 415);
        }
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0 || !is_file($tmp) || filesize($tmp) === 0) {
            @unlink($tmp);
            error_log('ffmpeg falhou (' . $code . '): ' . mb_substr(trim((string) $err), 0, 300));
            throw new DomainError('Não consegui preparar este áudio. Ouça pela web.', 415);
        }
        rename($tmp, $out);
        return $out;
    }

    /**
     * Áudio gravado no navegador (Chrome grava WebM, Safari grava MP4/AAC, Firefox grava Ogg) vira nota de voz do
     * WhatsApp: Ogg/Opus mono, o único formato que o WhatsApp mostra como "áudio de voz" (com a bolinha do microfone),
     * pela Evolution e pela API oficial. Sem ffmpeg ou com falha na conversão, devolve o original (a Evolution ainda
     * converte do lado dela). @return array{0:string, 1:string} [bytes, mime]
     */
    public function voiceNote(string $bytes, ?string $declaredMime): array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES || $this->ffmpeg === '') {
            return [$bytes, (string) $declaredMime];
        }
        $dir = sys_get_temp_dir();
        $in = tempnam($dir, 'talk-rec');
        $out = $in . '.ogg';
        try {
            file_put_contents($in, $bytes);
            $cmd = [$this->ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-i', $in, '-vn', '-ac', '1',
                '-ar', '48000', '-c:a', 'libopus', '-b:a', '32k', '-application', 'voip', '-f', 'ogg', $out];
            [$code, $err] = $this->run($cmd);
            if ($code !== 0 || !is_file($out) || filesize($out) === 0) {
                error_log('ffmpeg (nota de voz) falhou (' . $code . '): ' . mb_substr(trim($err), 0, 300));
                return [$bytes, (string) $declaredMime];
            }
            return [(string) file_get_contents($out), 'audio/ogg'];
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }

    /** @param list<string> $cmd @return array{0:int, 1:string} */
    private function run(array $cmd): array
    {
        $proc = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return [-1, 'ffmpeg não abriu'];
        }
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        return [proc_close($proc), $err];
    }

    /** @return array{path:string, mime:string, type:string, size:int, name:string} */
    public function save(string $bytes, ?string $declaredMime = null, ?string $originalName = null): array
    {
        $size = strlen($bytes);
        if ($size === 0) {
            throw new DomainError('Arquivo vazio.');
        }
        if ($size > self::MAX_BYTES) {
            throw new DomainError('Arquivo maior que 16 MB.');
        }
        $mime = $this->detect($bytes, $declaredMime);
        if (!isset(self::ALLOWED[$mime])) {
            throw new DomainError('Tipo de arquivo não aceito. Envie imagem, áudio, vídeo, PDF, Word, Excel ou texto.');
        }
        [$ext, $type] = self::ALLOWED[$mime];
        $rel = 'media/' . date('Y/m') . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
        $abs = $this->root . '/' . $rel;
        if (!is_dir(dirname($abs)) && !mkdir(dirname($abs), 0770, true) && !is_dir(dirname($abs))) {
            throw new \RuntimeException('Não consegui criar a pasta de arquivos.');
        }
        if (file_put_contents($abs, $bytes, LOCK_EX) !== $size) {
            throw new \RuntimeException('Não consegui gravar o arquivo.');
        }
        return ['path' => $rel, 'mime' => $mime, 'type' => $type, 'size' => $size, 'name' => self::cleanName($originalName, $ext)];
    }

    /** Caminho absoluto de um arquivo guardado (recusa qualquer coisa fora de media/). */
    public function absolute(string $rel): string
    {
        if (!preg_match('#^media/\d{4}/\d{2}/[a-f0-9]{32}\.[a-z0-9]{2,5}$#', $rel)) {
            throw new DomainError('Arquivo inválido.', 404);
        }
        $abs = $this->root . '/' . $rel;
        if (!is_file($abs)) {
            throw new DomainError('Arquivo não encontrado.', 404);
        }
        return $abs;
    }

    public static function cleanName(?string $name, string $ext): string
    {
        $name = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\"<>:|?*]+/u', '', (string) $name) ?? '');
        if ($name === '') {
            $name = 'arquivo-' . date('Ymd-His') . '.' . $ext;
        }
        return mb_substr($name, 0, 120);
    }

    private function detect(string $bytes, ?string $declared): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';
        $declared = $declared ? strtolower(trim(explode(';', $declared)[0])) : null;
        // Office moderno é um zip; áudio do WhatsApp às vezes vem como "video/ogg" ou "application/ogg"
        if (in_array($mime, ['application/zip', 'application/octet-stream'], true) && $declared && str_starts_with($declared, 'application/vnd.openxmlformats')) {
            return $declared;
        }
        if (in_array($mime, ['video/ogg', 'application/ogg'], true)) {
            return 'audio/ogg';
        }
        if ($mime === 'video/webm' && $declared && str_starts_with($declared, 'audio/')) {
            return 'audio/webm';
        }
        if ($mime === 'video/mp4' && $declared === 'audio/mp4') {
            return 'audio/mp4';
        }
        if ($mime === 'application/vnd.ms-office' || $mime === 'application/CDFV2') {
            return $declared && isset(self::ALLOWED[$declared]) ? $declared : 'application/msword';
        }
        return $mime;
    }
}
