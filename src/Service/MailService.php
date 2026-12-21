<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\EmailLog;
use App\Entity\ThirdParty;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Envoi d'e-mails : client SMTP natif (STARTTLS/SSL, AUTH LOGIN) sans dépendance externe.
 * Si l'envoi réel est désactivé (mailEnabled = false ou hôte SMTP vide), le message est
 * journalisé et écrit au format .eml dans var/log/mail/ (statut « logged »).
 */
class MailService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly KernelInterface $kernel,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * @param list<array{name: string, mime: string, content: string}> $attachments
     */
    public function send(
        Company $company,
        string $to,
        string $subject,
        string $htmlBody,
        string $type = 'manual',
        array $attachments = [],
        ?ThirdParty $thirdParty = null,
        ?CommercialDocument $document = null,
        ?User $user = null,
        ?string $replyTo = null,
    ): EmailLog {
        $to = trim($to);
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new \DomainException('Adresse e-mail du destinataire invalide ou manquante.');
        }
        $fromEmail = trim((string) ($company->mailFromEmail ?: $company->email ?: ''));
        if ($fromEmail === '' || filter_var($fromEmail, FILTER_VALIDATE_EMAIL) === false) {
            $fromEmail = 'no-reply@'.($this->hostname() ?: 'onefact.local');
        }
        $fromName = trim((string) ($company->mailFromName ?: $company->name)) ?: 'ONE FACT';
        $subject = trim(preg_replace('/[\r\n]+/', ' ', $subject) ?? $subject);

        $log = new EmailLog();
        $log->company = $company;
        $log->thirdParty = $thirdParty;
        $log->document = $document;
        $log->user = $user;
        $log->type = $type;
        $log->toEmail = $to;
        $log->subject = $subject;
        $log->body = $htmlBody;
        $log->attachments = array_map(
            fn (array $a) => ['name' => $a['name'], 'mime' => $a['mime'], 'size' => strlen($a['content'])],
            $attachments
        );
        $log->status = 'logged';

        $message = $this->buildMimeMessage($fromEmail, $fromName, $to, $subject, $htmlBody, $attachments, $replyTo, $company);

        if (!$company->mailEnabled || trim((string) $company->smtpHost) === '') {
            $log->status = 'logged';
            $log->error = null;
            $dir = $this->mailLogDir();
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $file = $dir.DIRECTORY_SEPARATOR.date('Ymd-His').'-'.bin2hex(random_bytes(4)).'.eml';
            @file_put_contents($file, $message);
        } else {
            try {
                $this->smtpSend($company, $fromEmail, $to, $message);
                $log->status = 'sent';
                $log->sentAt = new \DateTimeImmutable();
            } catch (\Throwable $e) {
                $log->status = 'failed';
                $log->error = mb_substr($e->getMessage(), 0, 2000);
            }
        }

        $this->em->persist($log);
        $this->em->flush();

        $this->audit->log(
            'email',
            'email_log',
            $log->id,
            sprintf('E-mail « %s » à %s : %s (%s)', $subject, $to, $log->getStatusLabel(), $log->getTypeLabel()),
            [
                'to' => $to,
                'type' => $type,
                'status' => $log->status,
                'attachments' => count($attachments),
                'document' => $document?->number,
                'error' => $log->error,
            ],
            $user,
            $company
        );

        return $log;
    }

    /**
     * @param list<array{name: string, mime: string, content: string}> $attachments
     */
    private function buildMimeMessage(
        string $fromEmail,
        string $fromName,
        string $to,
        string $subject,
        string $htmlBody,
        array $attachments,
        ?string $replyTo,
        Company $company,
    ): string {
        $domain = substr(strrchr($fromEmail, '@') ?: '@onefact.local', 1);
        $headers = [
            'Date: '.date('r'),
            'From: '.$this->encodeHeader($fromName).' <'.$fromEmail.'>',
            'To: <'.$to.'>',
            'Subject: '.$this->encodeHeader($subject),
            'Message-ID: <'.bin2hex(random_bytes(10)).'@'.$domain.'>',
            'MIME-Version: 1.0',
            'X-Mailer: ONE FACT',
        ];
        if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $headers[] = 'Reply-To: <'.$replyTo.'>';
        }
        $headers[] = 'List-Unsubscribe: <mailto:'.$fromEmail.'?subject=unsubscribe>';

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.$this->escape($subject).'</title></head><body style="font-family:Arial,Helvetica,sans-serif;color:#1e293b;line-height:1.5">'
            .$htmlBody
            .'<p style="margin-top:28px;color:#64748b;font-size:12px">'.$this->escape($company->name).' — '.$this->escape((string) ($company->email ?? '')).'</p>'
            .'</body></html>';

        if ($attachments === []) {
            $headers[] = 'Content-Type: text/html; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: base64';

            return implode("\r\n", $headers)."\r\n\r\n".chunk_split(base64_encode($html), 76, "\r\n");
        }

        $boundary = '=_OF_'.bin2hex(random_bytes(12));
        $headers[] = 'Content-Type: multipart/mixed; boundary="'.$boundary.'"';
        $parts = [];
        $parts[] = '--'.$boundary."\r\n".'Content-Type: text/html; charset=UTF-8'."\r\n".'Content-Transfer-Encoding: base64'."\r\n\r\n".chunk_split(base64_encode($html), 76, "\r\n");
        foreach ($attachments as $attachment) {
            $name = preg_replace('/[^A-Za-z0-9._\-]/', '_', $attachment['name']) ?: 'piece-jointe.bin';
            $mime = preg_match('#^[\w.+-]+/[\w.+-]+$#', $attachment['mime']) ? $attachment['mime'] : 'application/octet-stream';
            $parts[] = '--'.$boundary."\r\n"
                .'Content-Type: '.$mime.'; name="'.$name.'"'."\r\n"
                .'Content-Transfer-Encoding: base64'."\r\n"
                .'Content-Disposition: attachment; filename="'.$name.'"'."\r\n\r\n"
                .chunk_split(base64_encode($attachment['content']), 76, "\r\n");
        }
        $parts[] = '--'.$boundary."--\r\n";

        return implode("\r\n", $headers)."\r\n\r\n".implode('', $parts);
    }

    private function smtpSend(Company $company, string $fromEmail, string $to, string $message): void
    {
        $host = trim((string) $company->smtpHost);
        $port = $company->smtpPort > 0 ? $company->smtpPort : 25;
        $encryption = strtolower($company->smtpEncryption ?: 'none');
        $timeout = 10;
        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://').$host.':'.$port;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'peer_name' => $host,
            ],
        ]);
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($socket)) {
            throw new \RuntimeException(sprintf('Connexion SMTP impossible (%s:%d) : %s', $host, $port, $errstr ?: 'échec de connexion'));
        }
        stream_set_timeout($socket, $timeout);
        try {
            $this->expect($socket, [220], 'accueil');
            $clientName = $this->hostname() ?: 'localhost';
            $this->command($socket, 'EHLO '.$clientName, [250], 'EHLO');
            if ($encryption === 'tls') {
                $this->command($socket, 'STARTTLS', [220], 'STARTTLS');
                $method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                    $method |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                }
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                    $method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
                }
                if (@stream_socket_enable_crypto($socket, true, $method) !== true) {
                    throw new \RuntimeException('Échec de négociation TLS avec le serveur SMTP.');
                }
                $this->command($socket, 'EHLO '.$clientName, [250], 'EHLO après STARTTLS');
            } elseif (!in_array($encryption, ['ssl', 'tls', 'none', ''], true)) {
                throw new \RuntimeException('Mode de chiffrement SMTP invalide.');
            }
            $user = trim((string) $company->smtpUser);
            if ($user !== '') {
                $this->command($socket, 'AUTH LOGIN', [334], 'AUTH LOGIN');
                $this->command($socket, base64_encode($user), [334], 'AUTH utilisateur');
                $response = $this->command($socket, base64_encode((string) $company->smtpPassword), [235, 503], 'AUTH mot de passe');
                if (str_starts_with($response, '503')) {
                    throw new \RuntimeException('Authentification SMTP refusée.');
                }
            }
            $this->command($socket, 'MAIL FROM:<'.$fromEmail.'>', [250], 'MAIL FROM');
            $this->command($socket, 'RCPT TO:<'.$to.'>', [250, 251], 'RCPT TO');
            $this->command($socket, 'DATA', [354], 'DATA');
            $normalized = preg_replace('/\r\n|\r|\n/', "\r\n", $message) ?? $message;
            $stuffed = preg_replace('/^\./m', '..', $normalized) ?? $normalized;
            fwrite($socket, $stuffed."\r\n.\r\n");
            $this->expect($socket, [250], 'fin de DATA');
            try {
                fwrite($socket, "QUIT\r\n");
                fgets($socket, 512);
            } catch (\Throwable) {
            }
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    /**
     * @param resource $socket
     * @param list<int> $expected
     */
    private function command($socket, string $line, array $expected, string $label): string
    {
        $written = @fwrite($socket, $line."\r\n");
        if ($written === false) {
            throw new \RuntimeException('Écriture SMTP impossible ('.$label.').');
        }

        return $this->expect($socket, $expected, $label);
    }

    /**
     * @param resource $socket
     * @param list<int> $expected
     */
    private function expect($socket, array $expected, string $label): string
    {
        $response = '';
        for ($i = 0; $i < 100; $i++) {
            $chunk = fgets($socket, 2048);
            if ($chunk === false) {
                $meta = stream_get_meta_data($socket);
                if (!empty($meta['timed_out'])) {
                    throw new \RuntimeException('Délai d’attente SMTP dépassé ('.$label.').');
                }
                throw new \RuntimeException('Connexion SMTP interrompue ('.$label.').');
            }
            $response .= $chunk;
            if (strlen($chunk) < 4 || $chunk[3] === ' ') {
                break;
            }
        }
        $code = (int) substr(ltrim($response), 0, 3);
        if (!in_array($code, $expected, true)) {
            throw new \RuntimeException(sprintf('Réponse SMTP inattendue (%s) : %s', $label, trim($response)));
        }

        return trim($response);
    }

    private function mailLogDir(): string
    {
        return $this->kernel->getProjectDir().DIRECTORY_SEPARATOR.'var'.DIRECTORY_SEPARATOR.'log'.DIRECTORY_SEPARATOR.'mail';
    }

    private function hostname(): string
    {
        $name = gethostname();

        return is_string($name) && $name !== '' ? $name : 'localhost';
    }

    private function encodeHeader(string $value): string
    {
        if (preg_match('/^[\x20-\x7E]*$/', $value)) {
            return $value;
        }

        return '=?UTF-8?B?'.base64_encode($value).'?=';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
