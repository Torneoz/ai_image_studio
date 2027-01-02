<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Controller;

use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Render\Markup;
use Drupal\file\FileInterface;
use Drupal\ai_storyboard\Service\ScriptExporter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Exports generated storyboard frames as image collections and animatics.
 */
final class StoryboardExportController extends ControllerBase {

  /**
   * Downloads a saved script independently of generated media.
   */
  public function downloadScript(object $ai_storyboard, string $format): Response {
    if (!isset(ScriptExporter::FORMATS[$format])) {
      throw new NotFoundHttpException('Unknown script export format.');
    }
    $snapshot = [];
    if ($format === 'json') {
      $values = static function (object $entity): array {
        $result = [];
        foreach ($entity->getFields() as $name => $field) {
          if (!$field->getFieldDefinition()->isComputed() && $field->access('view')) {
            $result[$name] = $field->getValue();
          }
        }
        return $result;
      };
      $snapshot['project'] = $values($ai_storyboard);
      foreach (['ai_storyboard_scene' => 'scene_number', 'ai_storyboard_shot' => 'position', 'ai_storyboard_cast' => 'id'] as $type => $sort) {
        $storage = $this->storyboardEntityTypeManager->getStorage($type);
        $ids = $storage->getQuery()->accessCheck(FALSE)->condition('storyboard_id', $ai_storyboard->id())->sort($sort)->sort('id')->execute();
        $snapshot[$type] = [];
        foreach ($storage->loadMultiple($ids) as $entity) {
          if ($entity->access('view')) {
            $snapshot[$type][] = $values($entity);
          }
        }
      }
    }
    $body = ScriptExporter::render($format, (string) $ai_storyboard->label(), (string) $ai_storyboard->get('script')->value, $snapshot);
    $mime = match ($format) {
      'json' => 'application/json', 'fdx', 'osf' => 'application/xml',
      'rtf' => 'application/rtf', default => 'text/plain',
    };
    $response = new Response($body, 200, ['Content-Type' => $mime . '; charset=UTF-8']);
    $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $this->projectFilename($ai_storyboard) . '-script.' . $format));
    $response->headers->set('Cache-Control', 'private, no-store');
    $response->headers->set('X-Content-Type-Options', 'nosniff');
    return $response;
  }

  /** Downloads a complete human-readable storyboard report. */
  public function downloadReport(object $ai_storyboard): Response {
    $sections = [];
    $sections[] = '# ' . (string) $ai_storyboard->label();
    $sections[] = 'Generated ' . date('Y-m-d H:i:s T');
    $sections[] = '';
    $sections[] = '## Project';
    $sections[] = $this->reportFields($ai_storyboard, [
      'title', 'machine_name', 'status', 'creative_brief', 'script', 'continuity_bible',
      'character_bible', 'visual_style', 'aspect_ratio', 'shot_transition',
      'max_prompt_length', 'chat_model', 'image_model', 'video_model',
      'video_sequence_mode', 'video_duration', 'video_resolution', 'video_prompt',
      'audio_prompt', 'youtube_reference_url', 'default_thumbnail_prompt',
    ]);
    $audioMedia = $ai_storyboard->hasField('audio_media') ? $ai_storyboard->get('audio_media')->entity : NULL;
    $sections[] = '**Project audio media**' . "\n" . ($audioMedia ? $audioMedia->label() : 'None attached');
    $thumbnail = $ai_storyboard->hasField('default_thumbnail') ? $ai_storyboard->get('default_thumbnail')->entity : NULL;
    $sections[] = '**Default thumbnail**' . "\n" . ($thumbnail ? $thumbnail->label() : 'None attached');
    $sections[] = '## Scenes';
    foreach ($this->reportEntities($ai_storyboard, 'ai_storyboard_scene', 'scene_number') as $scene) {
      $sections[] = '### Scene ' . $scene->get('scene_number')->value . ' — ' . $scene->label();
      $sections[] = $this->reportFields($scene, [
        'source_label', 'source_revision', 'bible_snapshot', 'overrides',
        'script_excerpt', 'conditions', 'action', 'character_states',
      ]);
      $cast = array_map(static fn(object $entity): string => $entity->label(), $scene->get('cast_ids')->referencedEntities());
      $sections[] = '**Characters present**' . "\n" . ($cast ? implode(', ', $cast) : 'None listed');
      $sections[] = '';
    }
    $sections[] = '## Project characters';
    foreach ($this->reportEntities($ai_storyboard, 'ai_storyboard_cast', 'title') as $character) {
      $sections[] = '### ' . $character->label();
      $sections[] = $this->reportFields($character, [
        'source_label', 'source_revision', 'bible_snapshot', 'voice_snapshot',
        'voice_model', 'overrides',
      ]);
      $sections[] = '';
    }
    $sections[] = '## Shots';
    foreach ($this->reportEntities($ai_storyboard, 'ai_storyboard_shot', 'position') as $shot) {
      $scene = $shot->get('scene_id')->entity;
      $speaker = $shot->get('speaker_id')->entity;
      $sections[] = '### Scene ' . ($shot->get('scene_number')->value ?: '—') . ', Shot ' . ($shot->get('shot_number')->value ?: '—') . ' — ' . $shot->label();
      $sections[] = $this->reportFields($shot, [
        'position', 'status', 'duration', 'shot_size', 'camera_angle', 'camera_move',
        'lens', 'lighting', 'action', 'dialogue', 'characters_present', 'audio',
        'image_prompt', 'continuity_notes',
      ]);
      $sections[] = '**Scene link**' . "\n" . ($scene?->label() ?? 'None');
      $sections[] = '**Dialogue speaker**' . "\n" . ($speaker?->label() ?? 'None');
      foreach ([['Keyframe', 'studio_turn_id', 'image'], ['Video sequence', 'video_turn_id', 'video']] as [$label, $field, $mediaField]) {
        $turn = $shot->get($field)->entity;
        $file = $turn?->get($mediaField)->entity;
        $details = $file ? $file->getFileUri() : 'Not generated';
        if ($turn) {
          $details .= '\n' . 'Status: ' . $turn->get('status')->value;
          $details .= '\n' . 'Provider/model: ' . $turn->get('provider_id')->value . ' / ' . $turn->get('model_id')->value;
          $details .= '\n' . 'Cost: ' . ($turn->get('estimated_cost')->isEmpty() ? 'Unavailable' : '$' . number_format((float) $turn->get('estimated_cost')->value, 6) . ' USD (' . $turn->get('cost_source')->value . ')');
          if ($turn->get('error_message')->value) {
            $details .= '\n' . 'Error: ' . $turn->get('error_message')->value;
          }
        }
        $sections[] = '**' . $label . '**' . "\n" . $details;
      }
      $sections[] = '';
    }
    $response = new Response(implode("\n", $sections), 200, ['Content-Type' => 'text/markdown; charset=UTF-8']);
    $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $this->projectFilename($ai_storyboard) . '-storyboard-report.md'));
    $response->headers->set('Cache-Control', 'private, no-store');
    $response->headers->set('X-Content-Type-Options', 'nosniff');
    return $response;
  }

  /** Loads access-visible project records in a stable order. */
  private function reportEntities(object $board, string $type, string $sort): array {
    $storage = $this->storyboardEntityTypeManager->getStorage($type);
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('storyboard_id', $board->id())->sort($sort)->sort('id')->execute();
    return array_values(array_filter($storage->loadMultiple($ids), static fn(object $entity): bool => $entity->access('view')));
  }

  /** Formats selected nonempty entity fields with their human labels. */
  private function reportFields(object $entity, array $fields): string {
    $lines = [];
    foreach ($fields as $name) {
      if (!$entity->hasField($name) || $entity->get($name)->isEmpty() || !$entity->get($name)->access('view')) {
        continue;
      }
      $value = $entity->get($name)->value;
      $lines[] = '**' . (string) $entity->get($name)->getFieldDefinition()->getLabel() . '**' . "\n" . (string) $value;
    }
    return $lines ? implode("\n\n", $lines) : 'No details recorded.';
  }

  /**
   * Constructs the storyboard export controller.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $storyboardEntityTypeManager,
    private readonly FileSystemInterface $fileSystem,
    private readonly TransliterationInterface $transliteration,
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
   * Downloads generated keyframes and shot metadata as a ZIP archive.
   */
  public function downloadImages(object $ai_storyboard): BinaryFileResponse {
    $frames = $this->frames($ai_storyboard);
    if ($frames === []) {
      throw new NotFoundHttpException('This storyboard has no generated keyframes.');
    }

    $temporary_path = tempnam($this->fileSystem->getTempDirectory(), 'ai-storyboard-');
    if ($temporary_path === FALSE) {
      throw new \RuntimeException('Could not create a temporary archive.');
    }
    $archive = new \ZipArchive();
    if ($archive->open($temporary_path, \ZipArchive::OVERWRITE) !== TRUE) {
      @unlink($temporary_path);
      throw new \RuntimeException('Could not open the temporary archive.');
    }

    $manifest = [
      'title' => (string) $ai_storyboard->label(),
      'aspect_ratio' => (string) $ai_storyboard->get('aspect_ratio')->value,
      'shots' => [],
    ];
    foreach ($frames as $index => $frame) {
      $shot = $frame['shot'];
      $extension = strtolower(pathinfo($frame['file']->getFilename(), PATHINFO_EXTENSION));
      $filename = sprintf(
        '%03d-scene-%d-shot-%d-%s%s',
        $index + 1,
        $shot->get('scene_number')->value,
        $shot->get('shot_number')->value,
        $this->safeFilename((string) $shot->label()),
        $extension !== '' ? '.' . $extension : '',
      );
      $archive->addFile($frame['path'], 'images/' . $filename);
      $manifest['shots'][] = [
        'position' => (int) $shot->get('position')->value,
        'scene' => (int) $shot->get('scene_number')->value,
        'shot' => (int) $shot->get('shot_number')->value,
        'title' => (string) $shot->label(),
        'duration' => (float) $shot->get('duration')->value,
        'action' => (string) $shot->get('action')->value,
        'dialogue' => (string) $shot->get('dialogue')->value,
        'audio' => (string) $shot->get('audio')->value,
        'image' => 'images/' . $filename,
      ];
    }
    $archive->addFromString(
      'storyboard.json',
      (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
    );
    $archive->close();

    return $this->downloadResponse(
      $temporary_path,
      $this->projectFilename($ai_storyboard) . '-images.zip',
    );
  }

  /**
   * Downloads ordered video clips, falling back to timed keyframes.
   */
  public function downloadVideo(object $ai_storyboard): RedirectResponse {
    $id = $ai_storyboard->id();
    $token = bin2hex(random_bytes(16));
    $audioSource = $this->storyboardAudioPath($ai_storyboard) !== NULL ? 'project' : 'extracted';
    $durationMode = \Drupal::request()->query->get('duration') === 'audio' ? 'audio' : 'visual';
    if ($durationMode === 'audio' && !$this->audioSourcePath($ai_storyboard, $audioSource)) {
      // Audio-duration exports use the available Audio source as their timing
      // reference. Without one, export the existing shots at visual durations.
      $durationMode = 'visual';
      \Drupal::messenger()->addWarning($this->t('No Audio source is available. The MP4 will use visual shot durations.'));
    }
    $transition = (string) \Drupal::request()->query->get('transition', $ai_storyboard->get('shot_transition')->value ?: 'none');
    if (!array_key_exists($transition, \Drupal\ai_storyboard\Entity\Storyboard::SHOT_TRANSITIONS)) {
      $transition = 'none';
    }
    batch_set([
      'title' => $this->t('Rendering storyboard MP4 — @title', ['@title' => $ai_storyboard->label()]),
      'operations' => [[[self::class, 'renderStep'], [$id, $token, $durationMode, TRUE, TRUE, TRUE, $transition, $audioSource, $ai_storyboard->language()->getId()]]],
      'finished' => [self::class, 'renderFinished'],
    ]);
    // The export itself uses only saved shot media and FFmpeg. Mark the
    // storyboard return page so it can avoid live provider model discovery,
    // which is unrelated to the export and can fail when a provider is down.
    $redirect = $ai_storyboard->toUrl();
    $redirect->setOption('query', ['skip_model_discovery' => 1]);
    return batch_process($redirect);
  }

  private static function directory(string $token): string {
    return rtrim(\Drupal::service('file_system')->getTempDirectory(), '/') . '/ai-storyboard-render-' . $token;
  }

  public static function renderStep($id, string $token, string $durationMode, bool $includeAudio, bool $includeClipAudio, bool $includeSubtitles, string $transition, string $audioSource, string $langcode, array &$context): void {
    // A batch request may spend longer in FFmpeg than PHP's configured web
    // request limit. Each render step is bounded by its FFmpeg timeout, so do
    // not let the PHP execution limit kill the process first.
    @set_time_limit(0);
    $dir = self::directory($token);
    try {
      $controller = self::create(\Drupal::getContainer());
      $board = \Drupal::entityTypeManager()->getStorage('ai_storyboard')->load($id);
      if (!$board || !$board->access('view')) {
        throw new \RuntimeException('Storyboard unavailable.');
      }
      if ($langcode !== '' && $board->hasTranslation($langcode)) {
        $board = $board->getTranslation($langcode);
      }
      $state = &$context['sandbox'];
      if (!$state) {
        $frames = $controller->timelineFrames($board, $langcode);
        $specificDuration = NULL;
        if (preg_match('/^specific:(\d+)$/D', $durationMode, $durationMatch)) {
          $specificDuration = (float) $durationMatch[1];
          $durationMode = 'specific';
        }
        if ($durationMode === 'audio') {
          $audio = $controller->audioSourcePath($board, $audioSource);
          if (!$audio) {
            throw new \RuntimeException('Select an available Audio source for audio-matched duration.');
          }
          $probe = new Process(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $audio]);
          $probe->setTimeout(30);
          $probe->mustRun();
          $target = (float) trim($probe->getOutput());
        }
        elseif ($durationMode === 'specific') {
          $target = $specificDuration ?? 0.0;
        }
        else {
          $target = 0.0;
        }
        if (in_array($durationMode, ['audio', 'specific'], TRUE)) {
          if ($target <= 0 || !$frames) {
            throw new \RuntimeException($durationMode === 'specific' ? 'Cannot determine the requested render duration.' : 'Cannot determine narration duration.');
          }
          $visualDuration = array_sum(array_column($frames, 'duration'));
          $scale = $target / $visualDuration;
          foreach ($frames as &$frame) {
            $frame['source_duration'] = $frame['duration'];
            $frame['duration'] *= $scale;
          }
          unset($frame);
        }
        if (!$frames) {
          throw new \RuntimeException('Generate a storyboard keyframe or video first.');
        }
        if (!array_key_exists($transition, \Drupal\ai_storyboard\Entity\Storyboard::SHOT_TRANSITIONS)) {
          $transition = 'none';
        }
        $duration = array_sum(array_column($frames, 'duration'));
        $transitionDuration = 0.0;
        if ($transition !== 'none' && count($frames) > 1) {
          $shortestShot = min(array_column($frames, 'duration'));
          $transitionDuration = min(1.0, $shortestShot / 2);
          $expandedDuration = $duration + ($transitionDuration * (count($frames) - 1));
          $scale = $expandedDuration / $duration;
          foreach ($frames as &$frame) {
            $frame['source_duration'] ??= $frame['duration'];
            $frame['duration'] *= $scale;
          }
          unset($frame);
        }
        if (!mkdir($dir, 0700)) {
          throw new \RuntimeException('Cannot create render directory.');
        }
        // Use the same complete generated subtitles as the preview/export.
        // FFmpeg later muxes this SRT as a selectable soft subtitle stream.
        $subs = $includeSubtitles ? $controller->subtitleFileContents($board, $frames, $duration, TRUE) : '';
        if ($subs !== '' && file_put_contents("$dir/subs.srt", $subs) === FALSE) {
          throw new \RuntimeException('Cannot write subtitles.');
        }
        $state = [
          'duration' => $duration,
          'render_duration' => array_sum(array_column($frames, 'duration')),
          'transition' => $transition,
          'transition_duration' => $transitionDuration,
          'dimensions' => $controller->videoDimensions((string) $board->get('aspect_ratio')->value),
          'music' => $includeAudio ? $controller->audioSourcePath($board, $audioSource) : NULL,
          'index' => 0, 'offset' => 0, 'parts' => 0, 'render_started' => microtime(TRUE),
        ];
        foreach ($frames as $frame) {
          if (!$includeClipAudio) {
            $frame['audio'] = FALSE;
          }
          $frame['title'] = $frame['shot']->label();
          $frame['scene'] = $frame['shot']->get('scene_id')->entity?->label() ?: (string) $frame['shot']->get('scene_number')->value;
          unset($frame['shot'], $frame['file']);
          $state['frames'][] = $frame;
        }
      }
      $i = $state['index'];
      $count = count($state['frames']);
      $cmd = ['ffmpeg', '-nostdin', '-loglevel', 'error', '-y', '-filter_threads', '1', '-filter_complex_threads', '1', '-threads', '1'];
      if ($i < $count) {
        $frame = $state['frames'][$i];
        $offset = $state['offset'];
        $length = min(8, $frame['duration'] - $offset);
        [$w, $h] = $state['dimensions'];
        $ratio = ($frame['source_duration'] ?? $frame['duration']) / $frame['duration'];
        $sourceOffset = min($offset * $ratio, max(0, ($frame['source_duration'] ?? $frame['duration']) - 0.04));
        $retime = $frame['video'] ? 'setpts=' . (string) (1 / $ratio) . '*PTS,' : '';
        $input = $frame['video'] ? ['-ss', (string) $sourceOffset] : ['-loop', '1'];
        $cmd = array_merge($cmd, $input, ['-i', $frame['path']]);
        if (!$frame['audio']) {
          array_push($cmd, '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo');
        }
        $part = $state['parts'] . '.mkv';
        array_push($cmd, '-map', '0:v:0', '-map', $frame['audio'] ? '0:a:0' : '1:a:0',
          '-vf', $retime . "scale=$w:$h:force_original_aspect_ratio=decrease,pad=$w:$h:(ow-iw)/2:(oh-ih)/2:color=black,setsar=1,fps=25,format=yuv420p,tpad=stop_mode=clone:stop_duration=8",
          '-af', 'apad', '-t', (string) max(0.04, $length), '-ar', '48000', '-ac', '2',
          '-c:a', 'pcm_s16le', '-c:v', 'libx264', '-preset', 'ultrafast', '-crf', '20', '-threads', '1', $part);
        self::encode($cmd, $dir);
        $state['parts']++;
        $state['offset'] += $length;
        if ($state['offset'] >= $frame['duration'] - 0.00001) {
          $state['index']++;
          $state['offset'] = 0;
        }
        $elapsed = array_sum(array_column(array_slice($state['frames'], 0, $i), 'duration')) + $offset + $length;
        $hasTransitions = $state['transition'] !== 'none' && count($state['frames']) > 1;
        $renderWeight = $hasTransitions ? 0.70 : 0.90;
        $renderDuration = max(0.01, (float) $state['render_duration']);
        $context['finished'] = min($renderWeight, $renderWeight * $elapsed / $renderDuration);
        $formatTime = static function (float $seconds): string {
          $seconds = (int) floor($seconds);
          return sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
        };
        $wall = max(0.01, microtime(TRUE) - ($state['render_started'] ?? microtime(TRUE)));
        $remaining = $elapsed > 0 ? max(0, $wall * ($state['duration'] - $elapsed) / $elapsed) : 0;
        $metadata = t('Rendering shot @i of @count · Scene: @scene · @title · @elapsed / @total timeline · Elapsed: @wall', [
          '@i' => $i + 1, '@count' => $count,
          '@scene' => $frame['scene'], '@title' => $frame['title'],
          '@elapsed' => $formatTime($elapsed), '@total' => $formatTime($state['duration']),
          '@wall' => $formatTime($wall),
        ]);
        $estimates = t('Estimated remaining: @remaining · Estimated completion: @eta', [
          '@remaining' => $formatTime($remaining),
          '@eta' => \Drupal::service('date.formatter')->format((int) (time() + $remaining), 'custom', 'g:i:s a'),
        ]);
        $context['message'] = Markup::create((string) $metadata . '<br>' . (string) $estimates);
        return;
      }

      $context['message'] = t('Combining video, audio and subtitles');
      $hasTransitions = $state['transition'] !== 'none' && count($state['frames']) > 1;
      $mix = $state['music'] !== NULL;
      $subtitles = is_file("$dir/subs.srt");
      if ($hasTransitions) {
        // Remux each shot's short render chunks once. Then build one bounded
        // body clip and, except for the final shot, one short transition clip
        // per batch step. This avoids both the full-timeline filter graph and
        // repeatedly re-encoding an ever-growing merged video.
        if (empty($state['transition_clips_ready'])) {
          $partIndex = 0;
          foreach ($state['frames'] as $frameIndex => $frame) {
            $shotParts = (int) ceil((float) $frame['duration'] / 8);
            $shotList = '';
            for ($shotPart = 0; $shotPart < $shotParts; $shotPart++) {
              $shotList .= "file $partIndex.mkv\n";
              $partIndex++;
            }
            $shotListPath = "$dir/shot-$frameIndex.txt";
            if (file_put_contents($shotListPath, $shotList) === FALSE) {
              throw new \RuntimeException('Cannot write shot clip list.');
            }
            $shotCommand = ['ffmpeg', '-nostdin', '-loglevel', 'error', '-y', '-threads', '1', '-f', 'concat', '-safe', '0', '-i', "shot-$frameIndex.txt", '-c', 'copy', "shot-$frameIndex.mkv"];
            self::encode($shotCommand, $dir, 120.0);
            unlink($shotListPath);
          }
          $state['transition_clips_ready'] = TRUE;
          $state['transition_piece_index'] = 0;
        }

        $pieceIndex = (int) $state['transition_piece_index'];
        $frameCount = count($state['frames']);
        if ($pieceIndex < $frameCount) {
          $frameDuration = (float) $state['frames'][$pieceIndex]['duration'];
          $transitionDuration = (float) $state['transition_duration'];
          $start = $pieceIndex > 0 ? $transitionDuration : 0.0;
          $endTrim = $pieceIndex < $frameCount - 1 ? $transitionDuration : 0.0;
          $bodyDuration = max(0.04, $frameDuration - $start - $endTrim);
          $bodyCommand = ['ffmpeg', '-nostdin', '-loglevel', 'error', '-y', '-threads', '1', '-ss', (string) $start,
            '-i', 'shot-' . $pieceIndex . '.mkv', '-t', (string) $bodyDuration,
            '-vf', 'fps=25,format=yuv420p,setsar=1',
            '-af', sprintf('aresample=48000,aformat=sample_rates=48000:channel_layouts=stereo,apad=whole_dur=%.6F,atrim=duration=%.6F', $bodyDuration, $bodyDuration),
            '-c:v', 'libx264', '-preset', 'ultrafast', '-crf', '20', '-threads', '1', '-c:a', 'pcm_s16le', '-ar', '48000', '-ac', '2', 'body-' . $pieceIndex . '.mkv'];
          self::encode($bodyCommand, $dir, max(120.0, ($bodyDuration * 4) + 60));

          if ($pieceIndex < $frameCount - 1) {
            $leftDuration = (float) $state['frames'][$pieceIndex]['duration'];
            $leftStart = max(0.0, $leftDuration - $transitionDuration);
            $graph = sprintf(
              '[0:v]trim=start=%.6F:duration=%.6F,setpts=PTS-STARTPTS,fps=25,format=yuv420p,setsar=1[v0];[1:v]trim=start=0:duration=%.6F,setpts=PTS-STARTPTS,fps=25,format=yuv420p,setsar=1[v1];[v0][v1]xfade=transition=%s:duration=%.6F:offset=0[vout];[0:a]atrim=start=%.6F:duration=%.6F,asetpts=PTS-STARTPTS,aresample=48000,aformat=sample_rates=48000:channel_layouts=stereo,apad=whole_dur=%.6F,atrim=duration=%.6F[a0];[1:a]atrim=start=0:duration=%.6F,asetpts=PTS-STARTPTS,aresample=48000,aformat=sample_rates=48000:channel_layouts=stereo,apad=whole_dur=%.6F,atrim=duration=%.6F[a1];[a0][a1]acrossfade=d=%.6F:c1=tri:c2=tri[aout]',
              $leftStart, $transitionDuration, $transitionDuration, (string) $state['transition'], $transitionDuration,
              $leftStart, $transitionDuration, $transitionDuration, $transitionDuration,
              $transitionDuration, $transitionDuration,
              $transitionDuration, $transitionDuration,
            );
            $transitionCommand = ['ffmpeg', '-nostdin', '-loglevel', 'error', '-y', '-filter_threads', '1', '-filter_complex_threads', '1', '-threads', '1',
              '-i', 'shot-' . $pieceIndex . '.mkv', '-i', 'shot-' . ($pieceIndex + 1) . '.mkv', '-filter_complex', $graph,
              '-map', '[vout]', '-map', '[aout]', '-t', (string) $transitionDuration,
              '-c:v', 'libx264', '-preset', 'ultrafast', '-crf', '20', '-threads', '1', '-c:a', 'pcm_s16le', '-ar', '48000', '-ac', '2', 'transition-' . $pieceIndex . '.mkv'];
            self::encode($transitionCommand, $dir, 120.0);
          }

          $state['transition_piece_index']++;
          $context['finished'] = min(0.90, 0.70 + (0.20 * $state['transition_piece_index'] / $frameCount));
          $context['message'] = t('Preparing shot @i of @count', ['@i' => $pieceIndex + 1, '@count' => $frameCount]);
          return;
        }

        $pieces = '';
        for ($pieceIndex = 0; $pieceIndex < $frameCount; $pieceIndex++) {
          $pieces .= "file body-$pieceIndex.mkv\n";
          if ($pieceIndex < $frameCount - 1) {
            $pieces .= "file transition-$pieceIndex.mkv\n";
          }
        }
        if (file_put_contents("$dir/pieces.txt", $pieces) === FALSE) {
          throw new \RuntimeException('Cannot write transition clip list.');
        }
        $cmd = ['ffmpeg', '-nostdin', '-loglevel', 'error', '-y', '-threads', '1', '-f', 'concat', '-safe', '0', '-i', 'pieces.txt'];
        if ($mix) {
          array_push($cmd, '-i', $state['music']);
        }
        if ($subtitles) {
          array_push($cmd, '-f', 'srt', '-i', 'subs.srt');
        }
        if ($mix) {
          array_push($cmd, '-filter_complex', '[1:a]aresample=48000,aformat=sample_rates=48000:channel_layouts=stereo[narration];[0:a]aresample=48000,aformat=sample_rates=48000:channel_layouts=stereo[clip];[narration][clip]sidechaingate=threshold=0.015:ratio=9000:range=0:attack=20:release=350:makeup=1[open_narration];[open_narration][clip]amix=inputs=2:duration=first:dropout_transition=0:normalize=0,alimiter=limit=0.95[a]', '-map', '0:v', '-map', '[a]', '-c:v', 'copy');
        }
        else {
          array_push($cmd, '-map', '0:v', '-map', '0:a', '-c:v', 'copy');
        }
        if ($subtitles) {
          $subtitleInput = $mix ? '2:0' : '1:0';
          array_push($cmd, '-map', $subtitleInput, '-c:s', 'mov_text', '-metadata:s:s:0', 'handler_name=Subtitles', '-disposition:s:0', 'default');
        }
      }
      else {
        $list = '';
        for ($n = 0; $n < $state['parts']; $n++) {
          $list .= "file $n.mkv\n";
        }
        if (file_put_contents("$dir/list.txt", $list) === FALSE) {
          throw new \RuntimeException('Cannot write clip list.');
        }
        array_push($cmd, '-f', 'concat', '-i', 'list.txt');
        if ($mix) {
          array_push($cmd, '-i', $state['music']);
        }
        if ($subtitles) {
          array_push($cmd, '-f', 'srt', '-i', 'subs.srt');
        }
        array_push($cmd, '-map', '0:v', '-c:v', 'copy');
        if ($mix) {
          array_push($cmd, '-filter_complex', '[1:a]aresample=48000,aformat=sample_rates=48000:channel_layouts=stereo[narration];[0:a]aresample=48000,aformat=sample_rates=48000:channel_layouts=stereo[clip];[narration][clip]sidechaingate=threshold=0.015:ratio=9000:range=0:attack=20:release=350:makeup=1[open_narration];[open_narration][clip]amix=inputs=2:duration=first:dropout_transition=0:normalize=0,alimiter=limit=0.95[a]', '-map', '[a]');
        }
        else {
          array_push($cmd, '-map', '0:a');
        }
        if ($subtitles) {
          $subtitleInput = $mix ? '2:0' : '1:0';
          array_push($cmd, '-map', $subtitleInput, '-c:s', 'mov_text', '-metadata:s:s:0', 'handler_name=Subtitles', '-disposition:s:0', 'default');
        }
      }
      $context['finished'] = 0.95;
      $context['message'] = t('Finalizing MP4');
      array_push($cmd, '-t', (string) $state['duration'], '-c:a', 'aac', '-b:a', '192k', '-movflags', '+faststart', 'result.mp4');
      // Allow the final mux and fast-start relocation to finish on long videos.
      $final_encode_timeout = max(1800.0, ((float) $state['duration'] * 10) + 300);
      self::encode($cmd, $dir, $final_encode_timeout);
      if ($subtitles) {
        self::centerMovTextSubtitleTrack("$dir/result.mp4", $state['dimensions'][0], $state['dimensions'][1]);
      }
      foreach (glob("$dir/*") as $path) {
        if (basename($path) !== 'result.mp4') {
          unlink($path);
        }
      }
      \Drupal::service('tempstore.private')->get('ai_storyboard_export')->set($token, $id);
      $context['results'][] = ['id' => (int) $id, 'token' => $token, 'langcode' => $langcode];
      $context['finished'] = 1;
    }
    catch (\Throwable $e) {
      \Drupal::logger('ai_storyboard')->error('MP4 export failed: @error', ['@error' => $e->getMessage()]);
      if (is_dir($dir)) {
        \Drupal::service('file_system')->deleteRecursive($dir);
      }
      $context['results'][] = ['id' => (int) $id, 'langcode' => $langcode, 'error' => $e->getMessage()];
      $context['finished'] = 1;
    }
  }

  /** Centers the tx3g subtitle track in an MP4 produced by FFmpeg.
   *
   * SRT has no alignment setting that survives mov_text encoding. Set the
   * tx3g text region to the full video frame and use centered horizontal
   * justification so players have an explicit full-width region to align in.
   */
  private static function centerMovTextSubtitleTrack(string $path, int $width, int $height): void {
    $contents = @file_get_contents($path);
    if ($contents === FALSE) {
      throw new \RuntimeException('Cannot read the rendered MP4 to center its subtitle track.');
    }
    $search_from = 0;
    while (($type_offset = strpos($contents, 'stsd', $search_from)) !== FALSE) {
      $search_from = $type_offset + 4;
      $box_start = $type_offset - 4;
      if ($box_start < 0 || $type_offset + 12 > strlen($contents)) {
        continue;
      }
      $box_size = unpack('Nsize', substr($contents, $box_start, 4))['size'];
      if ($box_size < 16 || $box_start + $box_size > strlen($contents)) {
        continue;
      }
      $entry_count = unpack('Ncount', substr($contents, $type_offset + 8, 4))['count'];
      $entry_offset = $type_offset + 12;
      for ($entry = 0; $entry < $entry_count; $entry++) {
        if ($entry_offset + 8 > $box_start + $box_size) {
          break;
        }
        $entry_size = unpack('Nsize', substr($contents, $entry_offset, 4))['size'];
        if ($entry_size < 34 || $entry_offset + $entry_size > $box_start + $box_size) {
          break;
        }
        if (substr($contents, $entry_offset + 4, 4) === 'tx3g') {
          // The sample entry's size, type, reserved and data-reference fields
          // occupy the first 16 bytes. The text-specific fields follow them,
          // with justification at offsets 20 and 21 and the default text box
          // at offset 26. The default style's font size follows at offset 41.
          // Keep vertical placement at the bottom while centering each line
          // across a text region that spans the complete video frame. Use a
          // smaller default size so long narration lines remain legible and
          // fit comfortably inside that centered region.
          $contents[$entry_offset + 20] = "\x01";
          $contents[$entry_offset + 21] = "\xFF";
          $contents = substr_replace($contents, pack('nnnn', 0, 0, min(32767, $height), min(32767, $width)), $entry_offset + 26, 8);
          $contents[$entry_offset + 41] = "\x0A";
          if (file_put_contents($path, $contents, LOCK_EX) === FALSE) {
            throw new \RuntimeException('Cannot save centered subtitle alignment in the rendered MP4.');
          }
          return;
        }
        $entry_offset += $entry_size;
      }
    }
    throw new \RuntimeException('The rendered MP4 subtitle track could not be located for alignment.');
  }

  private static function encode(array $cmd, string $dir, ?float $timeout = 120.0): void {
    $process = new Process($cmd, $dir);
    $process->setTimeout($timeout);
    $process->mustRun();
    clearstatcache();
    if (!filesize($dir . '/' . end($cmd))) {
      throw new \RuntimeException('FFmpeg produced an empty file.');
    }
  }

  public static function renderFinished(bool $success, array $results): void {
    if (!$success || !$results) {
      \Drupal::messenger()->addError(t('MP4 rendering failed. Check the Drupal log for details.'));
      return;
    }
    foreach ($results as $result) {
      $id = (int) ($result['id'] ?? 0);
      $langcode = (string) ($result['langcode'] ?? '');
      if (!empty($result['error'])) {
        \Drupal::messenger()->addError(t('The @language MP4 could not be rendered: @error', [
          '@language' => $langcode,
          '@error' => $result['error'],
        ]));
        continue;
      }
      $token = (string) ($result['token'] ?? '');
      if (!$id || $token === '') {
        continue;
      }
      $board = \Drupal::entityTypeManager()->getStorage('ai_storyboard')->load($id);
      $rendered_path = self::directory($token) . '/result.mp4';
      if (!$board || !is_file($rendered_path)) {
        \Drupal::messenger()->addError(t('The @language MP4 could not be saved.', ['@language' => $langcode]));
        continue;
      }
      try {
        $translation = $langcode !== '' && $board->hasTranslation($langcode)
          ? $board->getTranslation($langcode)
          : $board->getUntranslated();
        $directory = 'private://ai-storyboard-exports/' . $board->get('machine_name')->value;
        $file_system = \Drupal::service('file_system');
        $file_system->prepareDirectory($directory, \Drupal\Core\File\FileSystemInterface::CREATE_DIRECTORY | \Drupal\Core\File\FileSystemInterface::MODIFY_PERMISSIONS);
        $safe_langcode = preg_replace('/[^a-z0-9_-]+/i', '-', $translation->language()->getId());
        $uri = $directory . '/' . $board->get('machine_name')->value . '-' . $safe_langcode . '-latest.mp4';
        $file_system->copy($rendered_path, $uri, \Drupal\Core\File\FileExists::Replace);
        $files = \Drupal::entityTypeManager()->getStorage('file')->loadByProperties(['uri' => $uri]);
        $file = reset($files);
        if (!$file) {
          $file = \Drupal\file\Entity\File::create(['uri' => $uri, 'filename' => basename($uri), 'status' => 1]);
        }
        $file->set('status', 1)->save();
        $translation->set('finished_video', $file->id());
        if ($translation->language()->getId() === $board->getUntranslated()->language()->getId()) {
          $translation->set('last_rendered_video', $file->id());
        }
        $translation->save();
        $url = \Drupal\Core\Url::fromRoute('ai_storyboard.rendered_video', ['ai_storyboard' => $id, 'token' => $token], [
          'query' => ['langcode' => $translation->language()->getId()],
        ]);
        \Drupal::messenger()->addStatus(t('@language MP4 is ready. <a href=":url">Download MP4</a> within 24 hours.', [
          '@language' => $translation->language()->getName(),
          ':url' => $url->toString(),
        ]));
      }
      catch (\Throwable $exception) {
        \Drupal::logger('ai_storyboard')->error('Unable to persist @language MP4 for project @id: @error', [
          '@language' => $langcode,
          '@id' => $id,
          '@error' => $exception->getMessage(),
        ]);
        \Drupal::messenger()->addError(t('The @language MP4 was rendered but could not be saved to the Storyboard.', ['@language' => $langcode]));
      }
    }
  }

  public function renderedVideo(object $ai_storyboard, string $token): BinaryFileResponse {
    $path = self::directory($token) . '/result.mp4';
    $owner = \Drupal::service('tempstore.private')->get('ai_storyboard_export')->get($token);
    if ((string) $owner !== (string) $ai_storyboard->id() || !is_file($path) || filemtime($path) < time() - 86400) {
      throw new NotFoundHttpException();
    }
    $response = new BinaryFileResponse($path, 200, [], FALSE);
    $langcode = (string) \Drupal::request()->query->get('langcode', $ai_storyboard->language()->getId());
    $language_suffix = preg_replace('/[^a-z0-9_-]+/i', '-', $langcode);
    $response->setContentDisposition('attachment', $this->projectFilename($ai_storyboard) . '-' . $language_suffix . '-animatic.mp4');
    $response->headers->set('Cache-Control', 'private, no-store');
    return $response;
  }

  /** Serves the storyboard project's last generated full MP4. */
  public function lastRenderedVideo(object $ai_storyboard): BinaryFileResponse {
    $langcode = (string) \Drupal::request()->query->get('langcode', $ai_storyboard->language()->getId());
    if ($langcode !== '' && $ai_storyboard->hasTranslation($langcode)) {
      $ai_storyboard = $ai_storyboard->getTranslation($langcode);
    }
    $file = method_exists($ai_storyboard, 'getFinishedVideo')
      ? $ai_storyboard->getFinishedVideo()
      : $ai_storyboard->get('last_rendered_video')->entity;
    if (!$file || !is_file($file->getFileUri() ? \Drupal::service('file_system')->realpath($file->getFileUri()) : FALSE)) {
      throw new NotFoundHttpException();
    }
    $path = \Drupal::service('file_system')->realpath($file->getFileUri());
    $response = new BinaryFileResponse($path, 200, [], FALSE);
    $disposition = \Drupal::request()->query->get('download') ? 'attachment' : 'inline';
    $response->setContentDisposition($disposition, $file->getFilename());
    $response->headers->set('Cache-Control', 'private, no-store');
    return $response;
  }

  /** Downloads a SubRip subtitle file for the current storyboard timeline. */
  public function downloadSubtitles(object $ai_storyboard): Response|RedirectResponse {
    try {
      $frames = $this->subtitleTimelineFrames($ai_storyboard);
      $duration = $this->subtitleDuration($ai_storyboard, $frames);
      $contents = $this->subtitleFileContents($ai_storyboard, $frames, $duration, TRUE);
      if ($contents === '') {
        throw new \RuntimeException('No dialogue was found in the saved shots or screenplay.');
      }
      $response = new Response($contents, 200, ['Content-Type' => 'application/x-subrip; charset=UTF-8']);
      $subtitleBase = rtrim(mb_substr($this->safeFilename((string) $ai_storyboard->label()), 0, 200), '-');
      $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $subtitleBase . '-subtitles.srt'));
      $response->headers->set('Cache-Control', 'private, no-store');
      return $response;
    }
    catch (\Throwable $exception) {
      $this->messenger()->addError($this->t('Subtitles could not be created: @message', ['@message' => $exception->getMessage()]));
      return new RedirectResponse($ai_storyboard->toUrl()->toString());
    }
  }

  /** Builds an SRT preview from the complete saved storyboard timeline. */
  public function buildSubtitlePreview(object $ai_storyboard): string {
    $frames = $this->subtitleTimelineFrames($ai_storyboard);
    return $this->subtitleFileContents(
      $ai_storyboard,
      $frames,
      $this->subtitleDuration($ai_storyboard, $frames),
      TRUE,
    );
  }

  /**
   * Loads keyframes or preferred completed videos in storyboard order.
   */
  private function frames(object $storyboard, bool $prefer_video = FALSE, ?string $langcode = NULL): array {
    $shot_storage = $this->storyboardEntityTypeManager->getStorage('ai_storyboard_shot');
    $shot_ids = $shot_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('storyboard_id', $storyboard->id())
      ->sort('position', 'ASC')
      ->sort('id', 'ASC')
      ->execute();
    $frames = [];
    foreach ($shot_storage->loadMultiple($shot_ids) as $shot) {
      if ($langcode !== NULL && $shot->hasTranslation($langcode)) {
        $shot = $shot->getTranslation($langcode);
      }
      if ($prefer_video) {
        $video_turn = $shot->get('video_turn_id')->entity;
        $video = $video_turn?->get('video')->entity;
        if ($video instanceof FileInterface && $video_turn->get('status')->value === 'completed') {
          $path = $this->fileSystem->realpath($video->getFileUri());
          if ($path !== FALSE && is_file($path)) {
            $frames[] = ['shot' => $shot, 'file' => $video, 'path' => $path, 'video' => TRUE];
            continue;
          }
        }
      }
      $turn = $shot->get('studio_turn_id')->entity;
      $file = $turn?->get('image')->entity;
      if (!$file instanceof FileInterface) {
        continue;
      }
      $path = $this->fileSystem->realpath($file->getFileUri());
      if ($path !== FALSE && is_file($path)) {
        $frames[] = ['shot' => $shot, 'file' => $file, 'path' => $path, 'video' => FALSE];
      }
    }
    return $frames;
  }

  /** Adds clip durations and stream metadata to the ordered storyboard frames. */
  private function timelineFrames(object $storyboard, ?string $langcode = NULL): array {
    $frames = $this->frames($storyboard, TRUE, $langcode);
    foreach ($frames as &$frame) {
      $frame['duration'] = max(0.1, (float) $frame['shot']->get('duration')->value);
      $frame['audio'] = FALSE;
      if (!$frame['video']) {
        continue;
      }
      if ((new ExecutableFinder())->find('ffprobe') === NULL) {
        throw new \RuntimeException('FFprobe is required to read generated video durations.');
      }
      $probe = new Process([
        'ffprobe', '-v', 'error', '-show_entries',
        'format=duration:stream=codec_type', '-of', 'json', $frame['path'],
      ]);
      $probe->setTimeout(30);
      $probe->run();
      $metadata = json_decode($probe->getOutput(), TRUE) ?: [];
      $duration = (float) ($metadata['format']['duration'] ?? 0);
      if (!$probe->isSuccessful() || $duration <= 0) {
        throw new \RuntimeException(sprintf('The video for "%s" could not be read.', $frame['shot']->label()));
      }
      $frame['duration'] = $duration;
      $frame['audio'] = in_array('audio', array_column($metadata['streams'] ?? [], 'codec_type'), TRUE);
    }
    unset($frame);

    return $frames;
  }

  /** Builds a complete subtitle timeline, including shots without media yet. */
  private function subtitleTimelineFrames(object $storyboard, ?string $langcode = NULL): array {
    $rendered = [];
    foreach ($this->timelineFrames($storyboard, $langcode) as $frame) {
      $rendered[(string) $frame['shot']->id()] = $frame;
    }

    $storage = $this->storyboardEntityTypeManager->getStorage('ai_storyboard_shot');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('storyboard_id', $storyboard->id())
      ->sort('position', 'ASC')
      ->sort('id', 'ASC')
      ->execute();
    $frames = [];
    foreach ($storage->loadMultiple($ids) as $shot) {
      if ($langcode !== NULL && $shot->hasTranslation($langcode)) {
        $shot = $shot->getTranslation($langcode);
      }
      $id = (string) $shot->id();
      $frames[] = $rendered[$id] ?? [
        'shot' => $shot,
        'duration' => max(0.1, (float) $shot->get('duration')->value),
        'audio' => FALSE,
        'video' => FALSE,
      ];
    }
    return $frames;
  }

  /** Creates estimated SRT cues from screenplay dialogue or shot dialogue. */
  private function subtitleFileContents(object $storyboard, array $frames, float $timeline_duration, bool $prefer_script_dialogue = FALSE): string {
    if ($timeline_duration <= 0) {
      return '';
    }
    $script_text = (string) $storyboard->get('script')->value;
    if ($prefer_script_dialogue && trim($script_text) !== '') {
      return $this->formatSubtitleCues($this->weightedSubtitleCues($script_text, 0, $timeline_duration));
    }
    if ($frames === []) {
      return '';
    }
    $script_entity = $storyboard->get('script_entity_id')->entity;
    $narration_mode = $script_entity && $script_entity->get('writing_mode')->value === 'narration';
    $script_dialogue = [];
    $paragraphs = ScriptExporter::paragraphs($script_text);
    $speaker = '';
    foreach ($paragraphs as $paragraph) {
      if ($paragraph['type'] === 'Character') {
        $speaker = trim($paragraph['text']);
      }
      elseif ($paragraph['type'] === 'Dialogue') {
        $line = trim($paragraph['text']);
        if ($line !== '') {
          $script_dialogue[] = ($speaker !== '' ? $speaker . ': ' : '') . $line;
        }
      }
      elseif ($paragraph['type'] === 'Scene Heading' || $paragraph['type'] === 'Transition') {
        $speaker = '';
      }
    }

    // Also recognize compact screenplay lines such as `Harper: "..."`.
    // These are common in imported and AI drafted scripts, but the general
    // screenplay paragraph parser expects speaker cues on their own lines.
    $inline_dialogue = [];
    preg_match_all('/(?:^|\s)([\p{L}][\p{L}\p{N}\'’.-]*(?:\s+[\p{L}][\p{L}\p{N}\'’.-]*){0,3}):\s*("(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\')/mu', $script_text, $quoted_matches, PREG_SET_ORDER);
    foreach ($quoted_matches as $match) {
      $inline_dialogue[] = trim($match[1]) . ': ' . trim($match[2]);
    }
    foreach (preg_split('/\R/u', $script_text) ?: [] as $line) {
      if (preg_match('/"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'/u', $line)) {
        continue;
      }
      if (preg_match('/^\s*([\p{L}][\p{L}\p{N}\'’.-]*(?:\s+[\p{L}][\p{L}\p{N}\'’.-]*){0,3}):\s*(\S.*)$/u', trim($line), $match)) {
        $inline_dialogue[] = trim($match[1]) . ': ' . trim($match[2]);
      }
    }
    $script_dialogue = array_values(array_unique(array_merge($script_dialogue, $inline_dialogue)));

    $cues = [];
    if ($prefer_script_dialogue && $script_dialogue !== []) {
      $cues = $this->weightedSubtitleCues(implode("\n", $script_dialogue), 0, $timeline_duration);
    }
    elseif ($prefer_script_dialogue && ($narration_mode || !array_filter($paragraphs, static fn (array $paragraph): bool => in_array($paragraph['type'], ['Character', 'Scene Heading', 'Transition'], TRUE)))) {
      // Narration scripts are often plain prose, so the screenplay parser
      // classifies them as action. Keep that complete text as the SRT source.
      $narration = array_map(
        static fn (array $paragraph): string => trim($paragraph['text']),
        array_filter($paragraphs, static fn (array $paragraph): bool => $paragraph['type'] === 'Action' && trim($paragraph['text']) !== ''),
      );
      if ($narration !== []) {
        $cues = $this->weightedSubtitleCues(implode("\n", $narration), 0, $timeline_duration);
      }
    }
    $time = 0.0;
    if ($cues === []) {
      foreach ($frames as $frame) {
        $dialogue = trim((string) $frame['shot']->get('dialogue')->value);
        $duration = (float) $frame['duration'];
        if ($dialogue !== '') {
          $cues = array_merge($cues, $this->weightedSubtitleCues($dialogue, $time, $duration));
        }
        $time += $duration;
      }
    }

    // Fall back to screenplay dialogue if the shot breakdown omitted it.
    if ($cues === []) {
      if ($script_dialogue !== []) {
        $cues = $this->weightedSubtitleCues(implode("\n", $script_dialogue), 0, $timeline_duration);
      }
    }

    return $this->formatSubtitleCues($cues);
  }

  /** Formats subtitle cues as a complete SRT document. */
  private function formatSubtitleCues(array $cues): string {
    $srt = '';
    foreach ($cues as $index => $cue) {
      $srt .= ($index + 1) . "\n"
        . $this->subtitleTimestamp($cue['start']) . ' --> ' . $this->subtitleTimestamp($cue['end']) . "\n"
        . $cue['text'] . "\n\n";
    }
    return $srt;
  }

  /** Uses the supplied audio duration, falling back to the storyboard timeline. */
  private function subtitleDuration(object $storyboard, array $frames): float {
    $audio = $this->storyboardAudioPath($storyboard);
    if ($audio === NULL && $storyboard->hasField('script_source_audio')) {
      $file = $storyboard->get('script_source_audio')->entity;
      if ($file instanceof FileInterface) {
        $path = $this->fileSystem->realpath($file->getFileUri());
        $audio = $path !== FALSE && is_file($path) ? $path : NULL;
      }
    }
    if ($audio !== NULL) {
      if ((new ExecutableFinder())->find('ffprobe') === NULL) {
        throw new \RuntimeException('FFprobe is required to read the supplied audio duration.');
      }
      $probe = new Process(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $audio]);
      $probe->setTimeout(30);
      $probe->run();
      $duration = (float) trim($probe->getOutput());
      if (!$probe->isSuccessful() || $duration <= 0) {
        throw new \RuntimeException('The supplied audio duration could not be read.');
      }
      return $duration;
    }
    return array_sum(array_column($frames, 'duration'));
  }

  /** Splits readable text into two-line cues and distributes them by length. */
  private function weightedSubtitleCues(string $text, float $start, float $duration): array {
    $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)));
    if ($text === '' || $duration <= 0) {
      return [];
    }
    $words = preg_split('/\s+/u', $text) ?: [];
    $lines = [];
    $line = '';
    foreach ($words as $word) {
      if (mb_strlen($word) > 42) {
        if ($line !== '') {
          $lines[] = $line;
          $line = '';
        }
        foreach (mb_str_split($word, 42) as $part) {
          $lines[] = $part;
        }
        continue;
      }
      $candidate = $line === '' ? $word : $line . ' ' . $word;
      if ($line !== '' && mb_strlen($candidate) > 42) {
        $lines[] = $line;
        $line = $word;
      }
      else {
        $line = $candidate;
      }
    }
    if ($line !== '') {
      $lines[] = $line;
    }
    $captions = [];
    foreach (array_chunk($lines, 2) as $lineset) {
      $captions[] = implode("\n", $lineset);
    }
    $weights = array_map(static fn (string $caption): int => max(1, mb_strlen(str_replace("\n", ' ', $caption))), $captions);
    $weight_total = array_sum($weights);
    $cues = [];
    $elapsed = 0.0;
    foreach ($captions as $index => $caption) {
      $cue_duration = $index === array_key_last($captions)
        ? $duration - $elapsed
        : $duration * $weights[$index] / $weight_total;
      $cues[] = ['start' => $start + $elapsed, 'end' => $start + $elapsed + $cue_duration, 'text' => $caption];
      $elapsed += $cue_duration;
    }
    return $cues;
  }

  /** Formats a timestamp for the SubRip file format. */
  private function subtitleTimestamp(float $seconds): string {
    $milliseconds = max(0, (int) round($seconds * 1000));
    $hours = intdiv($milliseconds, 3600000);
    $minutes = intdiv($milliseconds % 3600000, 60000);
    $whole_seconds = intdiv($milliseconds % 60000, 1000);
    $fraction = $milliseconds % 1000;
    return sprintf('%02d:%02d:%02d,%03d', $hours, $minutes, $whole_seconds, $fraction);
  }

  /** Gets the local file path for the project's selected Audio media item. */
  private function storyboardAudioPath(object $storyboard): ?string {
    if (!$storyboard->hasField('audio_media') || !$storyboard->get('audio_media')->entity) {
      return NULL;
    }
    $media = $storyboard->get('audio_media')->entity;
    $source_field = (string) ($media->getSource()->getConfiguration()['source_field'] ?? '');
    if ($source_field === '' || !$media->hasField($source_field)) {
      return NULL;
    }
    $file = $media->get($source_field)->entity;
    if (!$file instanceof FileInterface) {
      return NULL;
    }
    $path = $this->fileSystem->realpath($file->getFileUri());
    return $path !== FALSE && is_file($path) ? $path : NULL;
  }

  /** Gets a local path for the selected project or extracted Audio source. */
  private function audioSourcePath(object $storyboard, string $audioSource): ?string {
    if ($audioSource !== 'extracted') {
      return $this->storyboardAudioPath($storyboard);
    }
    if (!$storyboard->hasField('script_source_audio')) {
      return NULL;
    }
    $file = $storyboard->get('script_source_audio')->entity;
    if (!$file instanceof FileInterface) {
      return NULL;
    }
    $path = $this->fileSystem->realpath($file->getFileUri());
    return $path !== FALSE && is_file($path) ? $path : NULL;
  }

  /**
   * Returns an HD output canvas for a storyboard aspect ratio.
   */
  private function videoDimensions(string $aspect_ratio): array {
    return match ($aspect_ratio) {
      '9:16' => [720, 1280],
      '1:1' => [1080, 1080],
      '4:3' => [1280, 960],
      '2.39:1' => [1280, 536],
      default => [1280, 720],
    };
  }

  /**
   * Creates a self-cleaning attachment response.
   */
  private function downloadResponse(string $path, string $filename): BinaryFileResponse {
    $response = new BinaryFileResponse($path);
    $response->setContentDisposition(
      ResponseHeaderBag::DISPOSITION_ATTACHMENT,
      $filename,
    );
    $response->deleteFileAfterSend(TRUE);
    return $response;
  }

  /**
   * Converts a label into a portable, non-empty filename.
   */
  private function safeFilename(string $label): string {
    $filename = strtolower($this->transliteration->transliterate($label));
    $filename = trim((string) preg_replace('/[^a-z0-9]+/', '-', $filename), '-');
    return $filename !== '' ? $filename : 'storyboard';
  }

  /**
   * Uses the project identifier for downloads, preserving underscores.
   */
  private function projectFilename(object $storyboard): string {
    $name = (string) $storyboard->get('machine_name')->value;
    return preg_match('/^[a-z0-9_]+$/D', $name)
      ? $name
      : $this->safeFilename((string) $storyboard->label());
  }

}
