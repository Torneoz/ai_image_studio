<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Service;

use Drupal\key\KeyRepositoryInterface;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;

/** Extracts text from publicly available YouTube caption tracks. */
final class YouTubeTranscriptExtractor {

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly KeyRepositoryInterface $keyRepository,
  ) {}

  /**
   * Extracts a transcript and video title from a supported YouTube URL.
   *
   * @return array{title: string, language: string, transcript: string}
   *   The title, selected caption language, and plain transcript text.
   */
  public function extract(string $url): array {
    $video_id = $this->videoId($url);
    $key = $this->keyRepository->getKey('youtube_api');
    $api_key = trim((string) $key?->getKeyValue());
    if ($api_key === '') {
      throw new \RuntimeException('The YouTube API key is not configured.');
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

    $page = $this->request('https://www.youtube.com/watch', [
      'query' => ['v' => $video_id, 'hl' => 'en'],
      'headers' => ['User-Agent' => 'Mozilla/5.0 (compatible; StoryboardTranscript/1.0)'],
      'timeout' => 20,
      'http_errors' => FALSE,
    ], 'Could not load this YouTube video page.');
    if ($page->getStatusCode() !== 200) {
      throw new \RuntimeException('YouTube did not provide caption information for this video.');
    }
    $player = $this->playerResponse((string) $page->getBody());
    $tracks = $player['captions']['playerCaptionsTracklistRenderer']['captionTracks'] ?? [];
    if (!$tracks) {
      throw new \RuntimeException('This video has no publicly available captions or transcript.');
    }
    usort($tracks, static function (array $left, array $right): int {
      $left_rank = ($left['languageCode'] ?? '') === 'en' ? 0 : (str_starts_with((string) ($left['languageCode'] ?? ''), 'en-') ? 1 : 2);
      $right_rank = ($right['languageCode'] ?? '') === 'en' ? 0 : (str_starts_with((string) ($right['languageCode'] ?? ''), 'en-') ? 1 : 2);
      return $left_rank <=> $right_rank;
    });
    $track_url = (string) ($tracks[0]['baseUrl'] ?? '');
    if ($track_url === '') {
      throw new \RuntimeException('YouTube returned a caption track without a download URL.');
    }
    $track_url = preg_replace('/([?&])fmt=[^&]*/', '$1', $track_url) ?? $track_url;
    $track_url .= str_contains($track_url, '?') ? '&fmt=json3' : '?fmt=json3';
    $caption_response = $this->request($track_url, [
      'timeout' => 20,
      'http_errors' => FALSE,
    ], 'Could not retrieve the YouTube caption track.');
    if ($caption_response->getStatusCode() !== 200) {
      throw new \RuntimeException('YouTube could not provide the selected caption track.');
    }
    $caption_data = json_decode((string) $caption_response->getBody(), TRUE);
    $lines = [];
    foreach (($caption_data['events'] ?? []) as $event) {
      $text = implode('', array_map(static fn(array $segment): string => (string) ($segment['utf8'] ?? ''), $event['segs'] ?? []));
      $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? $text);
      if ($text !== '') {
        $lines[] = $text;
      }
    }
    $transcript = trim(implode("\n", $lines));
    if ($transcript === '') {
      throw new \RuntimeException('The selected YouTube caption track contained no transcript text.');
    }
    return [
      'title' => (string) ($video['snippet']['title'] ?? ''),
      'language' => (string) ($tracks[0]['languageCode'] ?? 'unknown'),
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

  /** Makes a GET request without leaking request URLs or API keys in errors. */
  private function request(string $url, array $options, string $error): ResponseInterface {
    try {
      return $this->httpClient->request('GET', $url, $options);
    }
    catch (\Throwable) {
      throw new \RuntimeException($error);
    }
  }

  /** Finds and decodes YouTube's embedded initial player response object. */
  private function playerResponse(string $html): array {
    if (!preg_match('/ytInitialPlayerResponse\s*=\s*/', $html, $match, PREG_OFFSET_CAPTURE)) {
      throw new \RuntimeException('YouTube did not expose caption information for this video.');
    }
    $start = $match[0][1] + strlen($match[0][0]);
    $open = strpos($html, '{', $start);
    if ($open === FALSE) {
      throw new \RuntimeException('YouTube returned invalid player data.');
    }
    $depth = 0;
    $in_string = FALSE;
    $escaped = FALSE;
    $length = strlen($html);
    for ($index = $open; $index < $length; $index++) {
      $character = $html[$index];
      if ($in_string) {
        if ($escaped) {
          $escaped = FALSE;
        }
        elseif ($character === '\\') {
          $escaped = TRUE;
        }
        elseif ($character === '"') {
          $in_string = FALSE;
        }
        continue;
      }
      if ($character === '"') {
        $in_string = TRUE;
      }
      elseif ($character === '{') {
        $depth++;
      }
      elseif ($character === '}' && --$depth === 0) {
        $decoded = json_decode(substr($html, $open, $index - $open + 1), TRUE);
        if (is_array($decoded)) {
          return $decoded;
        }
        break;
      }
    }
    throw new \RuntimeException('YouTube returned unreadable player data.');
  }

}
