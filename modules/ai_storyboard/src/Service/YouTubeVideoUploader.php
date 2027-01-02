<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Service;

use Drupal\file\FileInterface;
use Drupal\key\KeyRepositoryInterface;
use GuzzleHttp\ClientInterface;

/** Uploads a storyboard's latest rendered MP4 to the authenticated channel. */
final class YouTubeVideoUploader {

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly KeyRepositoryInterface $keyRepository,
    private readonly \Drupal\Core\File\FileSystemInterface $fileSystem,
  ) {}

  /** Returns whether OAuth client credentials and a refresh token are set. */
  public function isConfigured(): bool {
    return $this->credential('youtube_oauth_client_id', 'YOUTUBE_OAUTH_CLIENT_ID') !== ''
      && $this->credential('youtube_oauth_client_secret', 'YOUTUBE_OAUTH_CLIENT_SECRET') !== ''
      && $this->credential('youtube_oauth_refresh_token', 'YOUTUBE_OAUTH_REFRESH_TOKEN') !== '';
  }

  /** Returns the channel selected by the current OAuth credentials. */
  public function getAuthorizedChannel(): array {
    $accessToken = $this->getAccessToken();
    $response = $this->httpClient->request('GET', 'https://www.googleapis.com/youtube/v3/channels', [
      'query' => ['part' => 'id,snippet', 'mine' => 'true'],
      'headers' => ['Authorization' => 'Bearer ' . $accessToken],
      'timeout' => 30,
      'connect_timeout' => 15,
      'http_errors' => FALSE,
    ]);
    $data = json_decode((string) $response->getBody(), TRUE) ?: [];
    if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
      throw new \RuntimeException('Could not identify the authorized YouTube channel: ' . $this->responseError($response));
    }
    $channel = $data['items'][0] ?? NULL;
    if (!is_array($channel) || empty($channel['id'])) {
      throw new \RuntimeException('The authorized Google account has no YouTube channel available for uploads. Check that the refresh token was granted access to the intended YouTube channel.');
    }
    return [
      'id' => (string) $channel['id'],
      'title' => (string) ($channel['snippet']['title'] ?? $channel['id']),
    ];
  }

  /** Uploads the latest rendered MP4 and returns its YouTube video ID. */
  public function upload(object $storyboard, string $title, string $description, string $privacy): string {
    @set_time_limit(1800);
    $clientId = $this->credential('youtube_oauth_client_id', 'YOUTUBE_OAUTH_CLIENT_ID');
    $clientSecret = $this->credential('youtube_oauth_client_secret', 'YOUTUBE_OAUTH_CLIENT_SECRET');
    $refreshToken = $this->credential('youtube_oauth_refresh_token', 'YOUTUBE_OAUTH_REFRESH_TOKEN');
    if ($clientId === '' || $clientSecret === '' || $refreshToken === '') {
      throw new \RuntimeException('YouTube upload OAuth is not configured. Configure YOUTUBE_OAUTH_CLIENT_ID, YOUTUBE_OAUTH_CLIENT_SECRET, and YOUTUBE_OAUTH_REFRESH_TOKEN.');
    }

    $file = method_exists($storyboard, 'getFinishedVideo')
      ? $storyboard->getFinishedVideo()
      : $storyboard->get('last_rendered_video')->entity;
    if (!$file instanceof FileInterface) {
      throw new \RuntimeException('Generate and download an MP4 before uploading it to YouTube.');
    }
    $path = $this->fileSystem->realpath($file->getFileUri());
    if ($path === FALSE || !is_file($path) || !is_readable($path)) {
      throw new \RuntimeException('The latest rendered MP4 is not available on disk.');
    }

    $accessToken = $this->getAccessToken();
    $metadata = [
      'snippet' => [
        'title' => mb_substr(trim($title), 0, 100),
        'description' => mb_substr(trim($description), 0, 5000),
        'categoryId' => '22',
      ],
      'status' => [
        'privacyStatus' => $privacy,
        'selfDeclaredMadeForKids' => FALSE,
      ],
    ];
    $initResponse = $this->httpClient->request('POST', 'https://www.googleapis.com/upload/youtube/v3/videos', [
      'query' => ['uploadType' => 'resumable', 'part' => 'snippet,status'],
      'headers' => [
        'Authorization' => 'Bearer ' . $accessToken,
        'Content-Type' => 'application/json; charset=UTF-8',
        'X-Upload-Content-Type' => 'video/mp4',
        'X-Upload-Content-Length' => (string) filesize($path),
      ],
      'json' => $metadata,
      'timeout' => 30,
      'connect_timeout' => 15,
      'http_errors' => FALSE,
    ]);
    $uploadUrl = $initResponse->getHeaderLine('Location');
    if ($initResponse->getStatusCode() < 200 || $initResponse->getStatusCode() >= 300 || $uploadUrl === '') {
      throw new \RuntimeException('YouTube could not start the upload: ' . $this->responseError($initResponse));
    }

    $stream = fopen($path, 'rb');
    if ($stream === FALSE) {
      throw new \RuntimeException('Could not open the rendered MP4 for upload.');
    }
    try {
      $size = filesize($path);
      $offset = 0;
      $videoId = '';
      while ($offset < $size) {
        $chunk = fread($stream, min(8 * 1024 * 1024, $size - $offset));
        if ($chunk === FALSE || $chunk === '') {
          throw new \RuntimeException('Could not read the rendered MP4 during upload.');
        }
        $end = $offset + strlen($chunk) - 1;
        $uploadResponse = $this->httpClient->request('PUT', $uploadUrl, [
          'headers' => [
            'Authorization' => 'Bearer ' . $accessToken,
            'Content-Type' => 'video/mp4',
            'Content-Length' => (string) strlen($chunk),
            'Content-Range' => sprintf('bytes %d-%d/%d', $offset, $end, $size),
          ],
          'body' => $chunk,
          'timeout' => 180,
          'connect_timeout' => 30,
          'http_errors' => FALSE,
        ]);
        if ($uploadResponse->getStatusCode() === 308) {
          $offset = $end + 1;
          continue;
        }
        if ($uploadResponse->getStatusCode() < 200 || $uploadResponse->getStatusCode() >= 300) {
          throw new \RuntimeException('YouTube video upload failed: ' . $this->responseError($uploadResponse));
        }
        $uploadData = json_decode((string) $uploadResponse->getBody(), TRUE) ?: [];
        $videoId = (string) ($uploadData['id'] ?? '');
        $offset = $end + 1;
      }
    }
    finally {
      fclose($stream);
    }
    if ($videoId === '') {
      throw new \RuntimeException('YouTube accepted the upload but returned no video ID.');
    }
    return $videoId;
  }

  /** Exchanges the configured refresh token for an access token. */
  private function getAccessToken(): string {
    $clientId = $this->credential('youtube_oauth_client_id', 'YOUTUBE_OAUTH_CLIENT_ID');
    $clientSecret = $this->credential('youtube_oauth_client_secret', 'YOUTUBE_OAUTH_CLIENT_SECRET');
    $refreshToken = $this->credential('youtube_oauth_refresh_token', 'YOUTUBE_OAUTH_REFRESH_TOKEN');
    if ($clientId === '' || $clientSecret === '' || $refreshToken === '') {
      throw new \RuntimeException('YouTube upload OAuth is not configured. Configure YOUTUBE_OAUTH_CLIENT_ID, YOUTUBE_OAUTH_CLIENT_SECRET, and YOUTUBE_OAUTH_REFRESH_TOKEN.');
    }
    $tokenResponse = $this->httpClient->request('POST', 'https://oauth2.googleapis.com/token', [
      'form_params' => [
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'refresh_token' => $refreshToken,
        'grant_type' => 'refresh_token',
      ],
      'timeout' => 30,
      'connect_timeout' => 15,
      'http_errors' => FALSE,
    ]);
    $tokenData = json_decode((string) $tokenResponse->getBody(), TRUE) ?: [];
    $accessToken = (string) ($tokenData['access_token'] ?? '');
    if ($tokenResponse->getStatusCode() < 200 || $tokenResponse->getStatusCode() >= 300 || $accessToken === '') {
      $errorCode = (string) ($tokenData['error'] ?? 'unknown_error');
      $message = (string) ($tokenData['error_description'] ?? 'Google did not return an access token.');
      $guidance = match ($errorCode) {
        'unauthorized_client' => 'This refresh token may belong to another OAuth client. Create it using the same client ID and secret configured on this site, with the YouTube upload scope.',
        'invalid_client' => 'Check that the OAuth client ID and client secret belong to the same Google Cloud OAuth client.',
        'invalid_grant' => 'The refresh token may be expired, revoked, or issued to another OAuth client. Reauthorize and install the new refresh token.',
        default => '',
      };
      $details = sprintf('YouTube authorization failed (HTTP %d, %s): %s', $tokenResponse->getStatusCode(), $errorCode, $message);
      throw new \RuntimeException($details . ($guidance !== '' ? ' ' . $guidance : ''));
    }
    return $accessToken;
  }

  /** Reads a credential from Key or the corresponding environment variable. */
  private function credential(string $keyId, string $environmentName): string {
    $key = $this->keyRepository->getKey($keyId);
    $value = trim((string) $key?->getKeyValue());
    if ($value !== '') {
      return $value;
    }
    return trim((string) (getenv($environmentName) ?: ($_ENV[$environmentName] ?? $_SERVER[$environmentName] ?? '')));
  }

  /** Extracts a readable API error without exposing credentials. */
  private function responseError(\Psr\Http\Message\ResponseInterface $response): string {
    $data = json_decode((string) $response->getBody(), TRUE) ?: [];
    return (string) ($data['error']['message'] ?? $data['error_description'] ?? 'HTTP ' . $response->getStatusCode());
  }

}
