<?php
/*
* File: StartTlsInjectionTest.php
* Category: -
* Author: AccountDesk
* Created: 25.12.26
* Updated: -
*
* Description:
*  Plaintext data appended to the STARTTLS response stays in the read buffer of the stream and must not be
*  taken for responses of the encrypted session (STARTTLS response injection).
*/

namespace Tests;

use PHPUnit\Framework\TestCase;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;

class StartTlsInjectionTest extends TestCase {

    /** @var resource|null fake server process */
    protected $server = null;

    /** @var array<int, resource> pipes of the fake server process */
    protected array $pipes = [];

    protected string $cert_file = "";

    protected function tearDown(): void {
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->cert_file !== "") {
            unlink($this->cert_file);
        }
    }

    /**
     * Start a fake server which sends $injected in the same packet as its STARTTLS response, upgrades the
     * connection and answers every further command
     * @param string $injected
     *
     * @return int port
     */
    protected function startServer(string $injected): int {
        $key = openssl_pkey_new(["private_key_type" => OPENSSL_KEYTYPE_EC, "curve_name" => "prime256v1"]);
        $csr = openssl_csr_new(["commonName" => "localhost"], $key, ["digest_alg" => "sha256"]);
        openssl_x509_export(openssl_csr_sign($csr, null, $key, 1, ["digest_alg" => "sha256"]), $cert_pem);
        openssl_pkey_export($key, $key_pem);
        $this->cert_file = (string)tempnam(sys_get_temp_dir(), "php-imap-cert-");
        file_put_contents($this->cert_file, $cert_pem . $key_pem);

        $code = <<<'PHP'
            $server = stream_socket_server("tcp://127.0.0.1:0");
            echo substr(strrchr(stream_socket_get_name($server, false), ":"), 1) . "\n";
            $client = stream_socket_accept($server, 10);
            stream_set_timeout($client, 10);
            stream_context_set_option($client, "ssl", "local_cert", $argv[1]);
            stream_context_set_option($client, "ssl", "verify_peer", false);
            fwrite($client, "* OK ready\r\n");
            $tag = strtok((string)fgets($client), " ");
            fwrite($client, "$tag OK Begin TLS negotiation now.\r\n" . base64_decode($argv[2]));
            if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                while (($line = fgets($client)) !== false) {
                    fwrite($client, "* CAPABILITY IMAP4rev1 GENUINE\r\n" . strtok($line, " ") . " OK done\r\n");
                }
            }
            PHP;
        $command = [PHP_BINARY, "-r", $code, "--", basename($this->cert_file), base64_encode($injected)];
        $this->server = proc_open($command, [1 => ["pipe", "w"]], $this->pipes, dirname($this->cert_file));
        self::assertIsResource($this->server, "fake IMAP server could not be started");
        $port = (int)trim((string)fgets($this->pipes[1]));
        self::assertGreaterThan(0, $port, "fake IMAP server did not report its port");
        return $port;
    }

    protected function protocol(): ImapProtocol {
        $protocol = new ImapProtocol(Config::make(), false, "starttls");
        $protocol->setConnectionTimeout(5);
        return $protocol;
    }

    public function testPlaintextAfterTheStartTlsResponseIsRejected(): void {
        // the tag of the next command is predictable
        $port = $this->startServer("* CAPABILITY IMAP4rev1 INJECTED\r\nTAG2 OK done\r\n");

        try {
            $this->protocol()->connect("127.0.0.1", $port);
            self::fail("ConnectionFailedException expected");
        } catch (ConnectionFailedException $e) {
            self::assertInstanceOf(ConnectionFailedException::class, $e->getPrevious());
            self::assertSame("unexpected data before the TLS handshake", $e->getPrevious()->getMessage());
        }
    }

    public function testStartTlsWithoutExtraDataStillWorks(): void {
        $port = $this->startServer("");
        $protocol = $this->protocol();

        self::assertTrue($protocol->connect("127.0.0.1", $port));
        self::assertContains("GENUINE", $protocol->getCapabilities()->validatedData());
        $protocol->logout();
    }
}
