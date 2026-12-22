<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Service;

use Drupal\Core\File\FileExists;
use Drupal\file\FileInterface;
use Drupal\file\FileRepositoryInterface;
use Symfony\Component\Process\Process;

/** Extracts an audio-only MP3 from a public YouTube video. */
final class YouTubeSourceAudioExtractor {

  public function __construct(
    private readonly FileRepositoryInterface $fileRepository,
  ) {}

  /**
   * Reports the installed audio extraction tools and their versions.
   *
   * @return array{yt_dlp: ?string, ffmpeg: ?string}
   *   Version strings, or NULL when a tool cannot be run.
   */
  public function getReadiness(): array {
    return [
      'yt_dlp' => $this->version(['yt-dlp', '--version']),
      'ffmpeg' => $this->version(['ffmpeg', '-version']),
    ];
  }

  /**
   * Downloads and stores the source audio for a public YouTube video.
   *
   * @param string $url
   *   A supported YouTube video URL.
   * @param int $storyboardId
   *   The owning storyboard ID, used to organize the file URI.
   *
   * @return \Drupal\file\FileInterface
   *   The permanent Drupal file entity containing an MP3.
   */
  public function extract(string $url, int $storyboardId): FileInterface {
    $readiness = $this->getReadiness();
    if ($readiness['yt_dlp'] === NULL) {
      throw new \RuntimeException('yt-dlp is not installed or could not be started.');
    }
    if ($readiness['ffmpeg'] === NULL) {
      throw new \RuntimeException('FFmpeg is not installed or could not be started.');
    }
    $videoId = $this->videoId($url);
    $directory = sys_get_temp_dir() . '/ai-storyboard-audio-' . bin2hex(random_bytes(8));
    if (!mkdir($directory, 0700) && !is_dir($directory)) {
      throw new \RuntimeException('Could not create a temporary directory for source audio.');
    }
    $output = $directory . '/source.%(ext)s';
    try {
      $process = new Process([
        'yt-dlp',
        '--no-warnings',
        '--no-progress',
        '--no-playlist',
        '--extract-audio',
        '--audio-format', 'mp3',
        '--output', $output,
        '--',
        'https://www.youtube.com/watch?v=' . $videoId,
      ]);
      $process->setTimeout(600);
      $process->run();
      if (!$process->isSuccessful()) {
        $diagnostics = trim(implode("\n", array_filter([
          trim($process->getErrorOutput()),
          trim($process->getOutput()),
        ])));
        if ($diagnostics === '') {
          $diagnostics = 'yt-dlp returned no diagnostic output.';
        }
        if (mb_strlen($diagnostics) > 8000) {
          $diagnostics = mb_substr($diagnostics, 0, 8000) . "\n[Diagnostic output truncated after 8000 characters.]";
        }
        $exitCode = $process->getExitCode() ?? 'unknown';
        throw new \RuntimeException('yt-dlp failed with exit code ' . $exitCode . ".\n" . $diagnostics);
      }
      $matches = glob($directory . '/source.mp3') ?: [];
      if (!$matches || !is_file($matches[0]) || filesize($matches[0]) < 1) {
        throw new \RuntimeException('YouTube did not produce an audio file for this video.');
      }
      $destination = 'private://storyboard-source-audio/' . $storyboardId . '/youtube-' . $videoId . '.mp3';
      $targetDirectory = dirname($destination);
      if (!\Drupal::service('file_system')->prepareDirectory($targetDirectory, \Drupal\Core\File\FileSystemInterface::CREATE_DIRECTORY | \Drupal\Core\File\FileSystemInterface::MODIFY_PERMISSIONS)) {
        throw new \RuntimeException('Could not prepare private storage for source audio.');
      }
      $file = $this->fileRepository->writeData((string) file_get_contents($matches[0]), $destination, FileExists::Replace);
      $file->setPermanent();
      $file->save();
      return $file;
    }
    finally {
      foreach (glob($directory . '/*') ?: [] as $path) {
        if (is_file($path)) {
          unlink($path);
        }
      }
      rmdir($directory);
    }
  }

  /** Runs a version command and returns its first output line. */
  private function version(array $command): ?string {
    try {
      $process = new Process($command);
      $process->setTimeout(10);
      $process->run();
      if (!$process->isSuccessful()) {
        return NULL;
      }
      $line = trim(strtok($process->getOutput(), "\r\n") ?: '');
      return $line !== '' ? $line : NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /** Validates a URL and returns its 11-character YouTube ID. */
  private function videoId(string $url): string {
    $parts = parse_url(trim($url));
    $host = strtolower((string) ($parts['host'] ?? ''));
    $allowedHosts = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'www.youtu.be'];
    if (!in_array($host, $allowedHosts, TRUE)) {
      throw new \InvalidArgumentException('Enter a public YouTube video URL first.');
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

}
