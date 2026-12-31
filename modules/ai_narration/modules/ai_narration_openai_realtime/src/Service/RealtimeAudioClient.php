<?php

declare(strict_types=1);

namespace Drupal\ai_narration_openai_realtime\Service;

use Drupal\ai\Exception\AiResponseErrorException;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\key\KeyRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Generates narrated WAV audio through OpenAI's Realtime WebSocket API.
 */
final class RealtimeAudioClient {

  private const SAMPLE_RATE = 24000;

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly KeyRepositoryInterface $keyRepository,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Generates one complete speech response and packages its PCM audio as WAV.
   */
  public function generate(string $text, string $model, string $voice): AudioFile {
    if ($model !== 'gpt-realtime-2.1-mini') {
      throw new \InvalidArgumentException('Unsupported OpenAI Realtime narration model.');
    }
    $text = trim($text);
    if ($text === '') {
      throw new \InvalidArgumentException('Narration text cannot be empty.');
    }

    $keyId = (string) $this->configFactory->get('ai_provider_openai.settings')->get('api_key');
    $key = $keyId !== '' ? $this->keyRepository->getKey($keyId)?->getKeyValue() : NULL;
    if (!is_string($key) || $key === '') {
      throw new \RuntimeException('Configure an OpenAI API key in the OpenAI provider settings to use Realtime narration.');
    }

    $pcm = $this->requestAudio($key, $text, $voice);
    if ($pcm === '') {
      throw new AiResponseErrorException('OpenAI Realtime returned no audio data.');
    }
    return new AudioFile($this->wav($pcm), 'audio/wav', 'openai-realtime.wav');
  }

  /**
   * Opens a server-side Realtime session, sends text, and gathers audio deltas.
   */
  private function requestAudio(string $apiKey, string $text, string $voice): string {
    $errorNumber = 0;
    $errorMessage = '';
    $context = stream_context_create([
      'ssl' => [
        'verify_peer' => TRUE,
        'verify_peer_name' => TRUE,
        'peer_name' => 'api.openai.com',
      ],
    ]);
    $socket = @stream_socket_client('tls://api.openai.com:443', $errorNumber, $errorMessage, 30, STREAM_CLIENT_CONNECT, $context);
    if (!is_resource($socket)) {
      throw new \RuntimeException(sprintf('Could not connect to OpenAI Realtime (%s).', $errorMessage));
    }

    try {
      stream_set_timeout($socket, 300);
      $this->handshake($socket, $apiKey);
      $this->sendJson($socket, [
        'type' => 'session.update',
        'session' => [
          'type' => 'realtime',
          'instructions' => 'Read the supplied text aloud exactly as written. Do not add, remove, or paraphrase any words.',
          'output_modalities' => ['audio'],
          'audio' => [
            'output' => [
              'format' => ['type' => 'audio/pcm', 'rate' => self::SAMPLE_RATE],
              'voice' => $voice,
            ],
          ],
        ],
      ]);
      $this->sendJson($socket, [
        'type' => 'conversation.item.create',
        'item' => [
          'type' => 'message',
          'role' => 'user',
          'content' => [['type' => 'input_text', 'text' => $text]],
        ],
      ]);
      $this->sendJson($socket, ['type' => 'response.create', 'response' => ['output_modalities' => ['audio']]]);

      $audio = '';
      while (TRUE) {
        $event = json_decode($this->readMessage($socket), TRUE);
        if (!is_array($event)) {
          continue;
        }
        if (($event['type'] ?? '') === 'response.output_audio.delta' && !empty($event['delta'])) {
          $delta = base64_decode((string) $event['delta'], TRUE);
          if ($delta === FALSE) {
            throw new AiResponseErrorException('OpenAI Realtime returned malformed audio data.');
          }
          $audio .= $delta;
        }
        elseif (in_array($event['type'] ?? '', ['error', 'response.failed', 'response.incomplete'], TRUE)) {
          $message = $event['error']['message'] ?? $event['response']['status_details']['error']['message'] ?? 'The Realtime request failed.';
          throw new \RuntimeException((string) $message);
        }
        elseif (($event['type'] ?? '') === 'response.done') {
          if (($event['response']['status'] ?? 'completed') !== 'completed') {
            throw new \RuntimeException('OpenAI Realtime did not complete the narration response.');
          }
          break;
        }
      }
      return $audio;
    }
    catch (\Throwable $exception) {
      $this->logger->error('OpenAI Realtime narration failed: @message', ['@message' => $exception->getMessage()]);
      throw $exception;
    }
    finally {
      fclose($socket);
    }
  }

  /**
   * Performs the authenticated WebSocket upgrade. */
  private function handshake($socket, string $apiKey): void {
    $key = base64_encode(random_bytes(16));
    $path = '/v1/realtime?model=' . rawurlencode('gpt-realtime-2.1-mini');
    $request = "GET $path HTTP/1.1\r\n"
      . "Host: api.openai.com\r\n"
      . "Upgrade: websocket\r\n"
      . "Connection: Upgrade\r\n"
      . "Sec-WebSocket-Key: $key\r\n"
      . "Sec-WebSocket-Version: 13\r\n"
      . "Authorization: Bearer $apiKey\r\n\r\n";
    $this->writeAll($socket, $request);

    $headers = '';
    while (!str_contains($headers, "\r\n\r\n")) {
      $line = fgets($socket, 4096);
      if ($line === FALSE) {
        throw new \RuntimeException('OpenAI Realtime did not complete its WebSocket handshake.');
      }
      $headers .= $line;
      if (strlen($headers) > 32768) {
        throw new \RuntimeException('OpenAI Realtime returned oversized handshake headers.');
      }
    }
    $expected = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', TRUE));
    if (!preg_match('/^HTTP\/1\.1 101\b/m', $headers) || !preg_match('/^Sec-WebSocket-Accept:\s*' . preg_quote($expected, '/') . '\s*$/mi', $headers)) {
      throw new \RuntimeException('OpenAI Realtime rejected the WebSocket handshake.');
    }
  }

  /**
   * Sends a masked client text frame. */
  private function sendJson($socket, array $message): void {
    $payload = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $length = strlen($payload);
    $mask = random_bytes(4);
    $header = chr(0x81);
    if ($length < 126) {
      $header .= chr(0x80 | $length);
    }
    elseif ($length <= 65535) {
      $header .= chr(0x80 | 126) . pack('n', $length);
    }
    else {
      $header .= chr(0x80 | 127) . pack('NN', 0, $length);
    }
    $masked = '';
    for ($index = 0; $index < $length; $index++) {
      $masked .= $payload[$index] ^ $mask[$index % 4];
    }
    $this->writeAll($socket, $header . $mask . $masked);
  }

  /**
   * Reads and joins one complete WebSocket text message. */
  private function readMessage($socket): string {
    $message = '';
    $started = FALSE;
    while (TRUE) {
      $header = $this->readExact($socket, 2);
      $first = ord($header[0]);
      $second = ord($header[1]);
      $opcode = $first & 0x0F;
      $length = $second & 0x7F;
      if ($length === 126) {
        $length = unpack('nlength', $this->readExact($socket, 2))['length'];
      }
      elseif ($length === 127) {
        $parts = unpack('Nhigh/Nlow', $this->readExact($socket, 8));
        if ($parts['high'] !== 0) {
          throw new \RuntimeException('OpenAI Realtime sent an unsupported oversized frame.');
        }
        $length = $parts['low'];
      }
      $masked = ($second & 0x80) !== 0;
      $mask = $masked ? $this->readExact($socket, 4) : '';
      $payload = $this->readExact($socket, $length);
      if ($masked) {
        for ($index = 0; $index < $length; $index++) {
          $payload[$index] = $payload[$index] ^ $mask[$index % 4];
        }
      }
      if ($opcode === 8) {
        throw new \RuntimeException('OpenAI Realtime closed the connection before completing narration.');
      }
      if ($opcode === 9) {
        $this->sendControlFrame($socket, 10, $payload);
        continue;
      }
      if ($opcode === 1) {
        $message = $payload;
        $started = TRUE;
      }
      elseif ($opcode === 0 && $started) {
        $message .= $payload;
      }
      if (($first & 0x80) !== 0 && $started) {
        return $message;
      }
    }
  }

  /**
   * Sends a control frame such as pong. */
  private function sendControlFrame($socket, int $opcode, string $payload): void {
    $mask = random_bytes(4);
    $masked = '';
    for ($index = 0, $length = strlen($payload); $index < $length; $index++) {
      $masked .= $payload[$index] ^ $mask[$index % 4];
    }
    $this->writeAll($socket, chr(0x80 | $opcode) . chr(0x80 | strlen($payload)) . $mask . $masked);
  }

  /**
   * Reads exactly the requested byte count. */
  private function readExact($socket, int $length): string {
    $result = '';
    while (strlen($result) < $length) {
      $chunk = fread($socket, $length - strlen($result));
      if ($chunk === FALSE || $chunk === '') {
        $meta = stream_get_meta_data($socket);
        throw new \RuntimeException(!empty($meta['timed_out']) ? 'OpenAI Realtime timed out while generating audio.' : 'OpenAI Realtime ended the audio stream unexpectedly.');
      }
      $result .= $chunk;
    }
    return $result;
  }

  /**
   * Writes all bytes to a stream. */
  private function writeAll($socket, string $data): void {
    $offset = 0;
    while ($offset < strlen($data)) {
      $written = fwrite($socket, substr($data, $offset));
      if ($written === FALSE || $written === 0) {
        throw new \RuntimeException('Could not write to the OpenAI Realtime connection.');
      }
      $offset += $written;
    }
  }

  /**
   * Adds the standard 44-byte PCM WAV header. */
  private function wav(string $pcm): string {
    $dataLength = strlen($pcm);
    return 'RIFF' . pack('V', 36 + $dataLength) . 'WAVE'
      . 'fmt ' . pack('VvvVVvv', 16, 1, 1, self::SAMPLE_RATE, self::SAMPLE_RATE * 2, 2, 16)
      . 'data' . pack('V', $dataLength) . $pcm;
  }

}
