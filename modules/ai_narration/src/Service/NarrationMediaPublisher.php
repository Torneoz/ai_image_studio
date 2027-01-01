<?php

declare(strict_types=1);

namespace Drupal\ai_narration\Service;

use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;

/**
 * Publishes generated narration files into the configured Audio library.
 */
final class NarrationMediaPublisher {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FileSystemInterface $fileSystem,
    private readonly TransliterationInterface $transliteration,
  ) {}

  /**
   * Creates an Audio media item from a permanent generated narration file.
   */
  public function publish(
    FileInterface $file,
    string $title,
    string $languageCode = '',
    ?string $filenameName = NULL,
  ): MediaInterface {
    $languageCode = $this->normalizeLanguageCode($languageCode);
    $type = $this->entityTypeManager->getStorage('media_type')->load('audio');
    if ($type === NULL || $type->getSource()->getPluginId() !== 'audio_file') {
      throw new \RuntimeException('An Audio media type is required to save narration to the Media Library.');
    }
    $sourceField = $type->getSource()->getConfiguration()['source_field'] ?? '';
    if ($sourceField === '') {
      throw new \RuntimeException('The Audio media type has no configured source field.');
    }
    $this->renameAudioFile($file, $filenameName ?: $title, $languageCode);
    $media = $this->entityTypeManager->getStorage('media')->create([
      'bundle' => 'audio',
      'name' => rtrim($title) . ': ' . strtoupper($languageCode),
      $sourceField => ['target_id' => $file->id()],
    ]);
    $media->save();
    return $media;
  }

  /**
   * Renames the managed audio file using a slug and language code.
   */
  private function renameAudioFile(FileInterface $file, string $name, string $languageCode): void {
    $slug = strtolower($this->transliteration->transliterate($name, 'en', '-'));
    $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
    $slug = mb_substr($slug !== '' ? $slug : 'narration', 0, 120);
    $extension = pathinfo($file->getFilename(), PATHINFO_EXTENSION);
    $filename = $slug . '_' . $languageCode . ($extension !== '' ? '.' . $extension : '');
    $source = $file->getFileUri();
    $destination = rtrim(dirname($source), '/') . '/' . $filename;
    if ($source !== $destination) {
      $destination = $this->fileSystem->move($source, $destination, FileExists::Rename);
      $file->setFileUri($destination);
    }
    $file->setFilename(basename($destination));
    $file->save();
  }

  /**
   * Normalizes a provider language setting to a filename-safe code.
   */
  private function normalizeLanguageCode(string $languageCode): string {
    $languageCode = strtolower(str_replace('_', '-', trim($languageCode)));
    $languageCode = trim((string) preg_replace('/[^a-z0-9-]+/', '', $languageCode), '-');
    return $languageCode === '' || in_array($languageCode, ['auto', 'auto-detect', 'undetermined'], TRUE)
      ? 'und'
      : $languageCode;
  }

}
