<?php

declare(strict_types=1);

namespace Drupal\ai_image_studio\Controller;

use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Downloads all generated assets belonging to a Studio session.
 */
final class SessionDownloadController extends ControllerBase {

  /**
   * Constructs the session download controller.
   */
  public function __construct(
    protected EntityTypeManagerInterface $studioEntityTypeManager,
    protected FileSystemInterface $fileSystem,
    protected TransliterationInterface $transliteration,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('file_system'),
      $container->get('transliteration'),
    );
  }

  /**
   * Returns a ZIP containing every completed image and video result.
   */
  public function download(object $ai_image_studio_session): BinaryFileResponse {
    $turn_storage = $this->studioEntityTypeManager
      ->getStorage('ai_image_studio_turn');
    $turn_ids = $turn_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('session_id', $ai_image_studio_session->id())
      ->condition('status', 'completed')
      ->sort('created', 'ASC')
      ->sort('id', 'ASC')
      ->execute();

    $temporary_path = tempnam($this->fileSystem->getTempDirectory(), 'ai-studio-');
    if ($temporary_path === FALSE) {
      throw new \RuntimeException('Could not create a temporary archive.');
    }
    $archive = new \ZipArchive();
    if ($archive->open($temporary_path, \ZipArchive::OVERWRITE) !== TRUE) {
      @unlink($temporary_path);
      throw new \RuntimeException('Could not open the temporary archive.');
    }

    $asset_count = 0;
    foreach (array_values($turn_storage->loadMultiple($turn_ids)) as $index => $turn) {
      $file = !$turn->get('video')->isEmpty()
        ? $turn->get('video')->entity
        : $turn->get('image')->entity;
      if (!$file instanceof FileInterface) {
        continue;
      }
      $source_path = $this->fileSystem->realpath($file->getFileUri());
      if ($source_path === FALSE || !is_file($source_path)) {
        continue;
      }
      $extension = pathinfo($file->getFilename(), PATHINFO_EXTENSION);
      $base_name = $this->safeFilename((string) $this->t('version-@number', [
        '@number' => $index + 1,
      ]));
      $archive->addFile(
        $source_path,
        $base_name . ($extension !== '' ? '.' . strtolower($extension) : ''),
      );
      $asset_count++;
    }
    $archive->close();

    if ($asset_count === 0) {
      @unlink($temporary_path);
      throw new NotFoundHttpException('This session has no downloadable results.');
    }

    $download_name = $this->safeFilename((string) $ai_image_studio_session->label())
      . '-results.zip';
    $response = new BinaryFileResponse($temporary_path);
    $response->setContentDisposition(
      ResponseHeaderBag::DISPOSITION_ATTACHMENT,
      $download_name,
    );
    $response->deleteFileAfterSend(TRUE);
    return $response;
  }

  /**
   * Joins completed videos in turn order without re-encoding their streams.
   */
  public function joinVideos(
    object $ai_image_studio_session,
    Request $request,
  ): BinaryFileResponse|RedirectResponse {
    $executable_finder = new ExecutableFinder();
    if ($executable_finder->find('ffmpeg') === NULL || $executable_finder->find('ffprobe') === NULL) {
      $this->messenger()->addError($this->t('Joining videos requires FFmpeg and FFprobe on the server.'));
      return new RedirectResponse($ai_image_studio_session->toUrl()->toString());
    }

    $turn_storage = $this->studioEntityTypeManager
      ->getStorage('ai_image_studio_turn');
    $turn_ids = $turn_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('session_id', $ai_image_studio_session->id())
      ->condition('status', 'completed')
      ->condition('video.target_id', NULL, 'IS NOT NULL')
      ->sort('created', 'ASC')
      ->sort('id', 'ASC')
      ->execute();
    $requested_turn_ids = array_values(array_unique(array_filter(array_map(
      'intval',
      explode(',', (string) $request->query->get('turn_ids', '')),
    ))));
    if ($requested_turn_ids !== []) {
      $turn_ids = array_intersect($turn_ids, $requested_turn_ids);
    }
    $source_paths = [];
    foreach ($turn_storage->loadMultiple($turn_ids) as $turn) {
      $file = $turn->get('video')->entity;
      if (!$file instanceof FileInterface) {
        continue;
      }
      $path = $this->fileSystem->realpath($file->getFileUri());
      if ($path !== FALSE && is_file($path)) {
        $source_paths[] = $path;
      }
    }
    if (count($source_paths) < 2) {
      $this->messenger()->addError($this->t('At least two completed videos are required to create a joined video.'));
      return new RedirectResponse($ai_image_studio_session->toUrl()->toString());
    }

    $temporary_directory = $this->fileSystem->getTempDirectory();
    $output_path = tempnam($temporary_directory, 'ai-studio-joined-');
    if ($output_path === FALSE) {
      $this->messenger()->addError($this->t('Could not prepare temporary files for the joined video.'));
      return new RedirectResponse($ai_image_studio_session->toUrl()->toString());
    }

    $temporary_paths = [];
    try {
      $clips = array_map(fn (string $path): array => $this->videoMetadata($path), $source_paths);
      $reference_streams = $clips[0]['streams'];
      foreach (array_slice($clips, 1) as $clip) {
        if ($clip['streams'] !== $reference_streams) {
          throw new \RuntimeException('Selected clips use different video or audio formats. Choose clips with matching formats to join without re-encoding.');
        }
      }

      $concat_list_path = tempnam($temporary_directory, 'ai-studio-concat-');
      if ($concat_list_path === FALSE) {
        throw new \RuntimeException('Could not prepare the video join list.');
      }
      $temporary_paths[] = $concat_list_path;
      $concat_entries = [];
      foreach ($source_paths as $source_path) {
        // The concat demuxer expects matching stream layouts. Remux each
        // source to MPEG-TS while selecting only its actual video and audio
        // streams, which also drops optional MP4 cover-art streams. -c copy
        // preserves the existing encoded packets without generating clips.
        $segment_path = tempnam($temporary_directory, 'ai-studio-segment-');
        if ($segment_path === FALSE) {
          throw new \RuntimeException('Could not prepare a temporary video segment.');
        }
        $temporary_paths[] = $segment_path;
        $remux = new Process([
          'ffmpeg', '-y', '-i', $source_path,
          '-map', '0:v:0', '-map', '0:a:0?', '-c', 'copy',
          '-bsf:v', 'h264_mp4toannexb', '-f', 'mpegts', $segment_path,
        ]);
        $remux->setTimeout(120);
        $remux->run();
        if (!$remux->isSuccessful() || !is_file($segment_path)
          || filesize($segment_path) === 0) {
          throw new \RuntimeException(trim($remux->getErrorOutput()));
        }
        $concat_entries[] = "file '" . str_replace("'", "'\\''", $segment_path) . "'";
      }
      if (file_put_contents($concat_list_path, implode("\n", $concat_entries) . "\n") === FALSE) {
        throw new \RuntimeException('Could not write the video join list.');
      }

      $process = new Process([
        'ffmpeg', '-y', '-f', 'concat', '-safe', '0', '-i', $concat_list_path,
        '-map', '0:v:0', '-map', '0:a:0?', '-c', 'copy',
        '-movflags', '+faststart', '-f', 'mp4', $output_path,
      ]);
      $process->setTimeout(600);
      $process->run();
      if (!$process->isSuccessful() || !is_file($output_path)
        || filesize($output_path) === 0) {
        throw new \RuntimeException(trim($process->getErrorOutput()));
      }
    }
    catch (\Throwable $exception) {
      @unlink($output_path);
      $this->messenger()->addError($this->t('The videos could not be joined. FFmpeg reported: @message', [
        '@message' => mb_substr($exception->getMessage(), 0, 500),
      ]));
      return new RedirectResponse($ai_image_studio_session->toUrl()->toString());
    }
    finally {
      foreach ($temporary_paths as $temporary_path) {
        @unlink($temporary_path);
      }
    }
    $download_name = $this->safeFilename((string) $ai_image_studio_session->label())
      . '-joined.mp4';
    $response = new BinaryFileResponse($output_path);
    $response->setContentDisposition(
      ResponseHeaderBag::DISPOSITION_ATTACHMENT,
      $download_name,
    );
    $response->deleteFileAfterSend(TRUE);
    return $response;
  }

  /**
   * Reads the information required to normalize a source clip.
   */
  private function videoMetadata(string $path): array {
    $process = new Process([
      'ffprobe', '-v', 'error', '-show_entries',
      'stream=codec_type,codec_name,profile,pix_fmt,width,height,r_frame_rate,sample_rate,channels,channel_layout', '-of', 'json', $path,
    ]);
    $process->setTimeout(30);
    $process->run();
    if (!$process->isSuccessful()) {
      throw new \RuntimeException('Could not inspect a selected video.');
    }
    $metadata = json_decode($process->getOutput(), TRUE);
    if (!is_array($metadata)) {
      throw new \RuntimeException('Could not read selected video metadata.');
    }
    $video = NULL;
    $audio = NULL;
    foreach ($metadata['streams'] ?? [] as $stream) {
      if (($stream['codec_type'] ?? '') === 'video' && $video === NULL) {
        $video = $stream;
      }
      if (($stream['codec_type'] ?? '') === 'audio' && $audio === NULL) {
        $audio = $stream;
      }
    }
    if ($video === NULL || ($video['codec_name'] ?? '') !== 'h264'
      || ($audio !== NULL && ($audio['codec_name'] ?? '') !== 'aac')) {
      throw new \RuntimeException('Only H.264 video with optional AAC audio can be joined without re-encoding.');
    }
    $streams = [
      'video' => array_intersect_key($video, array_flip([
        'codec_name', 'profile', 'pix_fmt', 'width', 'height', 'r_frame_rate',
      ])),
      'audio' => $audio === NULL ? NULL : array_intersect_key($audio, array_flip([
        'codec_name', 'profile', 'sample_rate', 'channels', 'channel_layout',
      ])),
    ];
    if ((int) ($video['width'] ?? 0) < 2 || (int) ($video['height'] ?? 0) < 2) {
      throw new \RuntimeException('A selected video has no usable video stream.');
    }
    return ['streams' => $streams];
  }

  /**
   * Converts a label into a portable, non-empty filename.
   */
  private function safeFilename(string $label): string {
    $filename = strtolower($this->transliteration->transliterate($label));
    $filename = trim((string) preg_replace('/[^a-z0-9]+/', '-', $filename), '-');
    return $filename !== '' ? $filename : 'ai-image-studio';
  }

}
