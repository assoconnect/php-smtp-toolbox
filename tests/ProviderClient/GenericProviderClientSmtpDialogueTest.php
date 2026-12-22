<?php

declare(strict_types=1);

namespace AssoConnect\SmtpToolbox\Tests\ProviderClient;

use AssoConnect\SmtpToolbox\Exception\SmtpConnectionRuntimeException;
use AssoConnect\SmtpToolbox\Exception\SmtpTemporaryFailureException;
use AssoConnect\SmtpToolbox\ProviderClient\GenericProviderClient;
use AssoConnect\SmtpToolbox\Resolver\BounceTypeResolver;
use AssoConnect\SmtpToolbox\Specification\BounceIsCausedByInactiveUserSpecification;
use AssoConnect\SmtpToolbox\Specification\BounceIsCausedByUnknownUserSpecification;
use AssoConnect\SmtpToolbox\Specification\ExceptionComesFromTemporaryFailureSpecification;
use PHPMailer\PHPMailer\SMTP;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Plays the server replies over a local socket pair, so no mail server is reached. */
#[CoversClass(GenericProviderClient::class)]
class GenericProviderClientSmtpDialogueTest extends TestCase
{
    public function testDataSentBeforeTheTlsNegotiationAbortsTheCheck(): void
    {
        $this->expectException(SmtpConnectionRuntimeException::class);
        $this->expectExceptionMessage('Unexpected data received before TLS negotiation');

        $this->checkAgainst([
            '220 mx.example.org ready',
            '250-mx.example.org',
            '250 STARTTLS',
            '220 go ahead',
            '250 injected',
        ]);
    }

    public function testLongExtendedStatusCodeStaysInTheExceptionMessage(): void
    {
        $this->expectException(SmtpTemporaryFailureException::class);
        $this->expectExceptionCode(451);
        $this->expectExceptionMessage('4.7.500');

        $this->checkAgainst([
            '220 mx.example.org ready',
            '250 mx.example.org',
            '250 sender ok',
            '451 4.7.500 Server busy',
            '221 bye',
        ]);
    }

    /** @param list<string> $replies */
    private function checkAgainst(array $replies): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($sockets);
        [$clientSocket, $serverSocket] = $sockets;
        fwrite($serverSocket, implode("\r\n", $replies) . "\r\n");

        $connection = new class ($clientSocket) extends SMTP {
            /** @param resource $socket */
            public function __construct(private $socket)
            {
            }

            /**
             * @param string $host
             * @param int|null $port
             * @param int $timeout
             * @param array<mixed> $options
             * @return resource
             */
            protected function getSMTPConnection($host, $port = null, $timeout = 30, $options = [])
            {
                return $this->socket;
            }
        };

        $client = new class ($connection) extends GenericProviderClient {
            public function __construct(private readonly SMTP $connection)
            {
                parent::__construct(
                    new NullLogger(),
                    new ExceptionComesFromTemporaryFailureSpecification(),
                    new BounceIsCausedByUnknownUserSpecification(),
                    new BounceIsCausedByInactiveUserSpecification(),
                    new BounceTypeResolver(),
                    'hello.org',
                );
            }

            protected function createConnection(): SMTP
            {
                return $this->connection;
            }
        };

        try {
            $client->check('john@example.org', 'mx.example.org');
        } finally {
            fclose($serverSocket);
        }
    }
}
