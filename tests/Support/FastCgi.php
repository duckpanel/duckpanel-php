<?php

declare(strict_types=1);

final class FastCgi
{
    /** @var resource */
    private $socket;

    public function __construct(string $dir, string $event)
    {
        $socket = stream_socket_client("unix://$dir/socket", timeout: 2);
        if (!$socket) {
            throw new RuntimeException('FPM unavailable');
        }
        $this->socket = $socket;
        stream_set_timeout($socket, 6);
        $params = '';
        foreach (['SCRIPT_FILENAME' => "$dir/index.php", 'REQUEST_METHOD' => 'GET', 'EVENT' => $event] as $key => $value) {
            $params .= chr(strlen($key)) . pack('N', strlen($value) | 0x80000000) . $key . $value;
        }
        $this->record(1, pack('nx6', 1)); // BEGIN_REQUEST, responder
        $this->record(4, $params);
        $this->record(4, '');
        $this->record(5, '');
    }

    private function record(int $type, string $body): void
    {
        $data = pack('CCnnxx', 1, $type, 1, strlen($body)) . $body;
        if (fwrite($this->socket, $data) !== strlen($data)) {
            throw new RuntimeException('Short FastCGI write');
        }
    }

    private function read(int $size): string
    {
        $bytes = stream_get_contents($this->socket, $size);
        if ($bytes === false || strlen($bytes) !== $size) {
            throw new RuntimeException('Incomplete FastCGI response');
        }
        return $bytes;
    }

    public function response(): string
    {
        $output = '';
        do {
            $header = $this->read(8);
            $type = ord($header[1]);
            $length = ord($header[4]) * 256 + ord($header[5]);
            $data = $this->read($length);
            $this->read(ord($header[6]));
            if ($type === 6) {
                $output .= $data;
            } elseif ($type === 7 && $data !== '') {
                throw new RuntimeException($data);
            }
        } while ($type !== 3);
        fclose($this->socket);
        if (!preg_match('/\r\n\r\nok (\d+)$/D', $output, $match)) {
            throw new RuntimeException($output);
        }
        return $match[1];
    }
}
