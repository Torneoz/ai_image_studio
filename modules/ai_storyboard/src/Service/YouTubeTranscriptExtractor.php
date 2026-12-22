<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Service;

use Drupal\key\KeyRepositoryInterface;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;

/** Transcribes the audio of a public YouTube video using Gemini. */
final class YouTubeTranscriptExtractor {

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly KeyRepositoryInterface $keyRepository,
  ) {}

  /**
   * Extracts a full spoken transcript and video title from a public YouTube URL.
   *
   * @return array{title: string, language: string, transcript: string}
   *   The title, detected audio language, and plain transcript text.
   */
  public function extract(string $url): array {
    $video_id = $this->videoId($url);
    $key = $this->keyRepository->getKey('youtube_api');
    $api_key = trim((string) $key?->getKeyValue());
    if ($api_key === '') {
      throw new \RuntimeException('The YouTube API key is not configured.');
    }
    $gemini_key = $this->keyRepository->getKey('google_gemini_api_key');
    $gemini_api_key = trim((string) $gemini_key?->getKeyValue());
    if ($gemini_api_key === '') {
      throw new \RuntimeException('The Gemini API key is not configured.');
    }

    // Use the configured Data API key to validate the video and obtain its
    // public title. Never include the key or response body in an exception.
    $metadata = $this->request('https://www.googleapis.com/youtube/v3/videos', [
      'query' => ['part' => 'snippet', 'id' => $video_id, 'key' => $api_key],
      'timeout' => 15,
      'http_errors' => FALSE,
    ], 'Could not contact the YouTube Data API.');
    if ($metadata->getStatusCode() !== 200) {
      throw new \RuntimeException('YouTube could not validate this video. Check the API key and YouTube Data API access.');
    }
    $metadata_data = json_decode((string) $metadata->getBody(), TRUE);
    $video = $metadata_data['items'][0] ?? NULL;
    if (!is_array($video)) {
      throw new \RuntimeException('YouTube did not find a public video for this URL.');
    }

    // Gemini receives the public YouTube URL and requests its transcript layer
    // directly. This avoids downloading video/audio or relying on authored
    // YouTube caption tracks.
    $transcription = $this->request('https://generativelanguage.googleapis.com/v1beta/interactions', [
      'method' => 'POST',
      'headers' => [
        'Content-Type' => 'application/json',
        'x-goog-api-key' => $gemini_api_key,
      ],
      'json' => [
        'model' => 'gemini-helium',
        'input' => [
          [
            'type' => 'video',
            'uri' => $url,
            'processing' => [
              'type' => 'static',
              'content_layers' => ['transcript'],
            ],
          ],
          [
            'type' => 'text',
            'text' => 'Produce the complete transcript of all audible speech in this video, from beginning to end. Transcribe the audio itself, not existing subtitle or caption text. Preserve the spoken wording and order. Do not summarize, omit sections, or add timestamps or subtitle formatting. Use a speaker label only when the speaker is clearly identifiable. Mark unintelligible speech as [inaudible]. Return only the transcript.',
          ],
        ],
      ],
      'timeout' => 180,
      'connect_timeout' => 15,
      'http_errors' => FALSE,
    ], 'Could not contact Gemini to transcribe this video.');
    if ($transcription->getStatusCode() !== 200) {
      throw new \RuntimeException('Gemini could not transcribe this YouTube video. Check Gemini API access and whether the video is public.');
    }
    $response = json_decode((string) $transcription->getBody(), TRUE);
    $transcript = trim((string) ($response['output_text'] ?? ''));
    if ($transcript === '') {
      $transcript = $this->responseText($response);
    }
    if ($transcript === '') {
      throw new \RuntimeException('Gemini returned no transcript text for this video.');
    }
    return [
      'title' => (string) ($video['snippet']['title'] ?? ''),
      'language' => (string) ($video['snippet']['defaultAudioLanguage'] ?? $video['snippet']['defaultLanguage'] ?? 'detected'),
      'transcript' => $transcript,
    ];
  }

  /** Extracts an 11-character video ID from common YouTube URL forms. */
  private function videoId(string $url): string {
    $parts = parse_url(trim($url));
    $host = strtolower((string) ($parts['host'] ?? ''));
    $allowed_hosts = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'www.youtu.be'];
    if (!in_array($host, $allowed_hosts, TRUE)) {
      throw new \InvalidArgumentException('Enter a YouTube watch, Shorts, live, embed, or youtu.be URL.');
    }
    parse_str((string) ($parts['query'] ?? ''), $query);
    $id = in_array($host, ['youtu.be', 'www.youtu.be'], TRUE)
      ? trim((string) ($parts['path'] ?? ''), '/')
      : (string) ($query['v'] ?? '');
    if ($id === '' && preg_match('#^/(?:shorts|embed|live)/([A-Za-z0-9_-]{11})(?:/|$)#', (string) ($parts['path'] ?? ''), $matches)) {
      $id = $matches[1];
    }
    if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) {
      throw new \InvalidArgumentException('The YouTube URL does not contain a valid video ID.');
    }
    return $id;
  }

  /** Makes an HTTP request without leaking request URLs or API keys in errors. */
  private function request(string $url, array $options, string $error): ResponseInterface {
    try {
      return $this->httpClient->request($options['method'] ?? 'GET', $url, $options);
    }
    catch (\Throwable) {
      throw new \RuntimeException($error);
    }
  }

  /** Extracts transcript text from the Interactions response if needed. */
  private function responseText(array $response): string {
    foreach (($response['steps'] ?? []) as $step) {
      if (($step['type'] ?? '') !== 'model_output') {
        continue;
      }
      foreach (($step['content'] ?? []) as $content) {
        if (($content['type'] ?? '') === 'text' && is_string($content['text'] ?? NULL)) {
          return trim($content['text']);
        }
      }
    }
    return '';
  }

}
