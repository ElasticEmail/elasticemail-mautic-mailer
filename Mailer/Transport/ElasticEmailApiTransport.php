<?php

namespace MauticPlugin\ElasticEmailMailerBundle\Mailer\Transport;

use ElasticEmail\Api\EmailsApi;
use ElasticEmail\Configuration;
use ElasticEmail\Model\EmailBodyPart;
use ElasticEmail\Model\EmailBodyType;
use ElasticEmail\Model\EmailContent;
use ElasticEmail\Model\EmailHeader;
use ElasticEmail\Model\TransactionalEmail;
use ElasticEmail\Model\TransactionalEmailRecipients;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\MultipartStream;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class ElasticEmailApiTransport extends AbstractApiTransport
{
    private EmailsApi $api;

    private Configuration $config;

    public function __construct(
        string $apiKey,
        HttpClientInterface $client = null,
        EventDispatcherInterface $dispatcher = null,
        LoggerInterface $logger = null
    ) {
        $this->config = (new Configuration())->setApiKey('X-Auth-Token', $apiKey);
        $this->api = new EmailsApi(new Client(), $this->config);

        parent::__construct($client, $dispatcher, $logger);
    }

    public function onKernelException(ExceptionEvent $event)
    {
        return;

        $this->exception = $event->getThrowable();
    }

    protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
    {
        $this->config->setHost(sprintf('https://%s/v5', $this->host));

        $tempDir = $files = null;
        try {
            $payload = $this->getPayload($email);
            $files = $this->buildAttachments($email, $tempDir);

            // Attachments go as multipart parts: a JSON 'message' part and one 'attachments' part per file.
            $request = null === $files
                ? $this->api->emailsTransactionalPostRequest($payload)
                : $this->api->emailsTransactionalWithAttachmentsPostRequest($payload, $files);

            $body = $request->getBody();
            $headers = $request->getHeaders();
            if ($body instanceof MultipartStream) {
                $headers['Content-Type'] = ['multipart/form-data; boundary='.$body->getBoundary()];
            }
            $content = (string) $body;
            $body->close();
        } finally {
            $files = null;
            $this->removeTempDir($tempDir);
        }

        $response = $this->client->request($request->getMethod(), (string) $request->getUri(), [
            'headers' => $headers,
            'body' => $content,
        ]);

        try {
            $statusCode = $response->getStatusCode();
            $result = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            throw new HttpTransportException('Unable to send an email: '.$response->getContent(false).sprintf(' (code %d).', $statusCode), $response);
        } catch (TransportExceptionInterface $e) {
            throw new HttpTransportException('Could not reach the remote Elastic Email server.', $response, 0, $e);
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            // Errors are application/problem+json: {type, title, status, detail?, code, ...}
            if (isset($result['code'])) {
                throw new HttpTransportException(sprintf('Unable to send an email: %s (code %d, %s).', $result['detail'] ?? $result['title'] ?? 'unknown error', $statusCode, $result['code']), $response);
            }

            throw new HttpTransportException('Unable to send an email '.$response->getContent(false).sprintf(' (code %d).', $statusCode), $response);
        }

        // The result is in the envelope's 'data': a 'TransactionId', plus a 'MessageId' when the send has one recipient
        $data = $result['data'] ?? null;
        if (!\is_array($data) || !isset($data['TransactionId'])) {
            throw new HttpTransportException(sprintf('Unable to send an email: "%s" malformed api response.', $response->getContent(false)), $response);
        }

        $sentMessage->setMessageId($data['MessageId'] ?? $data['TransactionId']);

        return $response;
    }

    public function __toString(): string
    {
        return 'elasticemail+api://default';
    }

    private function getPayload(Email $email): TransactionalEmail
    {
        $from = [];
        foreach ($email->getFrom() as $address) {
            $from[] = $this->formatAddress($address);
        }

        $replyTo = [];
        if (null !== ($addresses = $email->getReplyTo())) {
            foreach ($addresses as $address) {
                $replyTo[] = $this->formatAddress($address);
            }
        }

        $content = (new EmailContent())
            ->setSubject($email->getSubject())
            ->setBody($this->buildBody($email))
            ->setFrom(implode(', ', $from));

        if (null !== ($headers = $this->buildHeaders($email))) {
            $content->setHeaders($headers);
        }

        if (!empty($replyTo)) {
            $content->setReplyTo(implode(', ', $replyTo));
        } else {
            $content->setReplyTo(implode(', ', $from));
        }

        return (new TransactionalEmail())
            ->setRecipients($this->buildRecipients($email))
            ->setContent($content);
    }

    private function buildRecipients(Email $email): TransactionalEmailRecipients
    {
        $tos = [];
        foreach ($email->getTo() as $address) {
            $tos[] = $this->formatAddress($address);
        }

        $ccs = [];
        foreach ($email->getCc() as $address) {
            $ccs[] = $this->formatAddress($address);
        }

        $bccs = [];
        foreach ($email->getBcc() as $address) {
            $bccs[] = $this->formatAddress($address);
        }

        return (new TransactionalEmailRecipients())
            ->setTo($tos)
            ->setCc($ccs)
            ->setBcc($bccs);
    }

    /**
     * @return EmailBodyPart[]
     */
    private function buildBody(Email $email): array
    {
        $body = [];

        if (!empty($email->getTextBody())) {
            $body[] = (new EmailBodyPart())
                ->setContent($email->getTextBody())
                ->setContentType(EmailBodyType::PLAIN_TEXT);
        }

        if (!empty($email->getHtmlBody())) {
            $body[] = (new EmailBodyPart())
                ->setContent($email->getHtmlBody())
                ->setContentType(EmailBodyType::HTML);
        }

        return $body;
    }

    /**
     * Writes each attachment to a temporary file named like the attachment, since the SDK sends files.
     * The caller removes $tempDir once the request body has been read.
     *
     * @return \SplFileObject[]|null
     */
    private function buildAttachments(Email $email, ?string &$tempDir): ?array
    {
        $attachments = $email->getAttachments();
        if (!empty($attachments)) {
            $tempDir = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'elasticemail-'.bin2hex(random_bytes(8));
            $list = [];

            foreach ($attachments as $i => $attachment) {
                $headers = $attachment->getPreparedHeaders();
                $name = basename(str_replace('\\', '/', (string) $headers->getHeaderParameter('Content-Disposition', 'name')));
                if ('' === $name || '.' === $name || '..' === $name) {
                    $name = 'attachment';
                }

                // One folder per attachment, so two attachments with the same name don't overwrite each other
                $dir = $tempDir.\DIRECTORY_SEPARATOR.$i;
                if (!mkdir($dir, 0700, true) || false === file_put_contents($dir.\DIRECTORY_SEPARATOR.$name, $attachment->getBody())) {
                    throw new TransportException(sprintf('Unable to write the attachment "%s" to a temporary file.', $name));
                }

                $list[] = new \SplFileObject($dir.\DIRECTORY_SEPARATOR.$name);
            }

            return $list;
        }

        return null;
    }

    private function removeTempDir(?string $tempDir): void
    {
        if (null === $tempDir || !is_dir($tempDir)) {
            return;
        }

        foreach (array_diff(scandir($tempDir) ?: [], ['.', '..']) as $dir) {
            $dir = $tempDir.\DIRECTORY_SEPARATOR.$dir;
            foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $file) {
                @unlink($dir.\DIRECTORY_SEPARATOR.$file);
            }
            @rmdir($dir);
        }
        @rmdir($tempDir);
    }

    private function buildHeaders(Email $email): ?array
    {
        $list = [];

        $headersToBypass = ['from', 'to', 'cc', 'bcc', 'subject', 'content-type'];
        foreach ($email->getHeaders()->all() as $name => $header) {
            if (\in_array($name, $headersToBypass, true)) {
                continue;
            }

            $list[] = (new EmailHeader())
                ->setName($header->getName())
                ->setValue($header->getBodyAsString());
        }

        return !empty($list) ? $list : null;
    }

    private function formatAddress(Address $address): string
    {
        if (!empty($address->getName())) {
            return sprintf('%s <%s>', $address->getName(), $address->getAddress());
        }

        return $address->getAddress();
    }
}