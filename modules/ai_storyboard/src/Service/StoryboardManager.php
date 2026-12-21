<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Service;

use Drupal\ai_image_studio\Service\ImageGenerator;
use Drupal\ai_image_studio\Service\SessionMachineName;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Persists shot breakdowns and delegates keyframe generation to Image Studio. */
final class StoryboardManager {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ImageGenerator $imageGenerator,
    private readonly SessionMachineName $machineName,
    private readonly NarrativeContext $narrative,
    private readonly BreakdownMerger $merger,
  ) {}

  /**
   * Merges without deleting shots; retained for callers of the original API.
   */
  public function replaceShots(object $storyboard, array $breakdown): int {
    $stats = $this->mergeBreakdown($storyboard, $breakdown);
    return $stats['created'] + $stats['updated'];
  }

  /**
   * Applies incremental suggestions and reports affected shots.
   */
  public function mergeBreakdown(object $storyboard, array $breakdown): array {
    return $this->merger->merge($storyboard, $breakdown);
  }

  /**
   * Prepares a session using the project machine name for generated assets.
   */
  public function prepareSession(object $storyboard): object {
    $session = $storyboard->get('studio_session_id')->entity;
    $name = (string) ($storyboard->get('machine_name')->value ?: $storyboard->label());
    if (!$session) {
      $session = $this->entityTypeManager->getStorage('ai_image_studio_session')->create([
        'title' => 'Storyboard: ' . $storyboard->label(),
        'machine_name' => $this->machineName->generate($name),
        'uid' => $storyboard->getOwnerId(),
        'status' => 'active',
      ]);
      $session->save();
      $storyboard->set('studio_session_id', $session->id())->save();
    }
    else {
      $name = $this->machineName->generate($name, (int) $session->id());
      if ($session->get('machine_name')->value !== $name) {
        $session->set('machine_name', $name)->save();
      }
    }
    return $session;
  }

  /**
   * Generates or regenerates one shot and returns the Image Studio turn.
   */
  public function generateShot(object $storyboard, object $shot, array $badge_settings = [], bool $queue = FALSE): object {
    $session = $this->prepareSession($storyboard);
    $after_prompt = trim((string) $storyboard->get('after_prompt')->value);
    // Keep character identity near the front so budget compaction cannot drop
    // the canonical bible before the shot-specific visual direction.
    $prompt = StoryboardPromptBudget::fit([
      'Create one production storyboard keyframe. No text, lettering, borders, split panels, or captions.',
      'CHARACTER BIBLE — use these canonical identities for every character shown. Preserve their appearance, age, clothing, colors, accessories, and distinguishing traits. Do not invent or alter character designs: ' . $storyboard->get('character_bible')->value,
      'VISUAL STYLE: ' . $storyboard->get('visual_style')->value,
      'ASPECT RATIO: ' . $storyboard->get('aspect_ratio')->value,
      'THIS SHOT: ' . $shot->get('image_prompt')->value,
      'COMPOSITION: ' . implode(', ', array_filter([$shot->get('shot_size')->value, $shot->get('camera_angle')->value, $shot->get('lens')->value, $shot->get('lighting')->value])),
      'SHOT CONTINUITY: ' . $shot->get('continuity_notes')->value,
      $after_prompt !== '' ? 'PROJECT GUIDANCE: ' . $after_prompt : '',
      $this->narrative->prompt($shot),
      'CONTINUITY BIBLE: ' . $storyboard->get('continuity_bible')->value,
    ], (int) $storyboard->get('max_prompt_length')->value ?: 4000);
    $references = $this->narrative->references($shot);
    $settings = ['aspect_ratio' => (string) $storyboard->get('aspect_ratio')->value, 'variations' => 1];
    $settings['skip_moderation'] = (bool) $storyboard->get('skip_moderation')->value;
    $supports_references = $this->imageGenerator->supportsMultipleImages((string) $storyboard->get('image_model')->value);
    $settings += array_intersect_key($badge_settings, ['show_ai_badge' => TRUE]);
    if ($references && $supports_references) {
      $settings['reference_file_ids'] = array_map(static fn(object $file): int => (int) $file->id(), $references);
    }
    $turn = $this->imageGenerator->generate(
      $session,
      $prompt,
      (string) $storyboard->get('image_model')->value,
      NULL,
      $supports_references ? ($references[0] ?? NULL) : NULL,
      $settings,
      queue: $queue,
    );
    $shot->set('studio_turn_id', $turn->id());
    $shot->set('status', $turn->get('status')->value === 'completed' ? 'generated' : 'draft');
    $shot->save();
    return $turn;
  }

  /** Generates a representative sample image for one Scene Card. */
  public function generateSceneCard(object $storyboard, object $scene): object {
    $shot_storage = $this->entityTypeManager->getStorage('ai_storyboard_shot');
    $shot_ids = $shot_storage->getQuery()->accessCheck(FALSE)
      ->condition('storyboard_id', $storyboard->id())
      ->condition('scene_id', $scene->id())
      ->sort('position')
      ->range(0, 1)
      ->execute();
    if (!$shot_ids) {
      throw new \RuntimeException('This Scene has no saved shot to use for its sample image.');
    }
    $shot = $shot_storage->load(reset($shot_ids));
    $session = $this->prepareSession($storyboard);
    $scene_location = trim((string) ($scene->get('overrides')->value ?: $scene->get('bible_snapshot')->value));
    $characters = $scene->get('cast_ids')->referencedEntities();
    if (!$characters) {
      $available_characters = $this->entityTypeManager->getStorage('ai_storyboard_cast')->loadByProperties([
        'storyboard_id' => $storyboard->id(),
      ]);
      $character_text = mb_strtolower(implode(' ', [
        (string) $scene->label(),
        (string) $scene->get('action')->value,
        (string) $shot->label(),
        (string) $shot->get('image_prompt')->value,
      ]));
      foreach ($available_characters as $candidate) {
        $name_parts = preg_split('/[^\pL\pN]+/u', mb_strtolower((string) $candidate->label()), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $name_parts = array_values(array_filter($name_parts, static fn(string $part): bool => !in_array($part, ['the', 'a', 'an'], TRUE)));
        foreach ($name_parts as $name_part) {
          if (preg_match('/(?<![\pL\pN])' . preg_quote($name_part, '/') . '(?![\pL\pN])/u', $character_text)) {
            $characters[] = $candidate;
            break;
          }
        }
      }
    }
    $character_context = [];
    foreach ($characters as $character) {
      $character_bible = trim((string) ($character->get('overrides')->value ?: $character->get('bible_snapshot')->value));
      $character_context[] = $character->label() . ($character_bible !== '' ? ': ' . $character_bible : '');
    }
    $prompt = StoryboardPromptBudget::fit([
      'Create one representative cinematic storyboard image for this Scene, showing its characters in their described location. Respect the project character bible and pinned or overridden location bible. No text, lettering, borders, or split panels.',
      'PROJECT CHARACTER BIBLE: ' . (string) $storyboard->get('character_bible')->value,
      'CHARACTERS PRESENT: ' . implode("\n", $character_context),
      'LOCATION: ' . (string) ($scene->get('source_label')->value ?: $scene->label()),
      'LOCATION BIBLE: ' . $scene_location,
      'SCENE CONDITIONS: ' . (string) $scene->get('conditions')->value,
      'SCENE ACTION: ' . (string) $scene->get('action')->value,
      'SHOT: ' . (string) $shot->get('image_prompt')->value,
      'NARRATIVE CHARACTERS AND LOCATION: ' . $this->narrative->prompt($shot),
      'VISUAL STYLE: ' . (string) $storyboard->get('visual_style')->value,
    ], (int) $storyboard->get('max_prompt_length')->value ?: 4000);
    $references_by_id = [];
    foreach ($this->narrative->references($shot) as $file) {
      $references_by_id[$file->id()] = $file;
    }
    foreach ($characters as $character) {
      foreach ($character->get('reference_snapshot')->referencedEntities() as $file) {
        $references_by_id[$file->id()] = $file;
      }
    }
    $references = array_values($references_by_id);
    $supports_references = $this->imageGenerator->supportsMultipleImages((string) $storyboard->get('image_model')->value);
    $settings = [
      'aspect_ratio' => (string) $storyboard->get('aspect_ratio')->value,
      'variations' => 1,
      'skip_moderation' => (bool) $storyboard->get('skip_moderation')->value,
    ];
    if ($references && $supports_references) {
      $settings['reference_file_ids'] = array_map(static fn(object $file): int => (int) $file->id(), $references);
    }
    $turn = $this->imageGenerator->generate(
      $session,
      $prompt,
      (string) $storyboard->get('image_model')->value,
      NULL,
      $supports_references ? ($references[0] ?? NULL) : NULL,
      $settings,
    );
    $image = $turn->get('image')->entity;
    if ($turn->get('status')->value === 'completed' && $image) {
      $scene->set('scene_card_image', $image->id())->save();
    }
    return $turn;
  }

  /**
   * Generates a location reference image for one Scene without characters.
   */
  public function generateLocationCard(object $storyboard, object $scene): object {
    $session = $this->prepareSession($storyboard);
    $location_name = trim((string) ($scene->get('source_label')->value ?: $scene->label()));
    $location_bible = trim((string) ($scene->get('overrides')->value ?: $scene->get('bible_snapshot')->value));
    if ($location_bible === '' && $scene->get('source_id')->entity) {
      $location_bible = trim((string) $scene->get('source_id')->entity->get('bible')->value);
    }
    $prompt = StoryboardPromptBudget::fit([
      'Create a clean visual reference image of one story location. Show the architecture, geography, materials, landmarks and spatial layout clearly. No people, characters, animals, story action, text, labels, borders or split panels.',
      'LOCATION: ' . $location_name,
      'PINNED LOCATION BIBLE: ' . $location_bible,
      'SCENE CONDITIONS: ' . (string) $scene->get('conditions')->value,
      'VISUAL STYLE: ' . (string) $storyboard->get('visual_style')->value,
      trim((string) $storyboard->get('after_prompt')->value) !== '' ? 'PROJECT GUIDANCE: ' . trim((string) $storyboard->get('after_prompt')->value) : '',
    ], (int) $storyboard->get('max_prompt_length')->value ?: 4000);
    $references = $scene->get('reference_snapshot')->referencedEntities();
    $settings = [
      'aspect_ratio' => (string) $storyboard->get('aspect_ratio')->value,
      'variations' => 1,
      'skip_moderation' => (bool) $storyboard->get('skip_moderation')->value,
    ];
    $supports_references = $this->imageGenerator->supportsMultipleImages((string) $storyboard->get('image_model')->value);
    if ($references && $supports_references) {
      $settings['reference_file_ids'] = array_map(static fn(object $file): int => (int) $file->id(), $references);
    }
    $turn = $this->imageGenerator->generate(
      $session,
      $prompt,
      (string) $storyboard->get('image_model')->value,
      NULL,
      $supports_references ? ($references[0] ?? NULL) : NULL,
      $settings,
    );
    $image = $turn->get('image')->entity;
    if ($turn->get('status')->value === 'completed' && $image) {
      $scene->set('location_card_image', $image->id())->save();
    }
    return $turn;
  }

  /** Generate and retain a portrait on a project character. */
  public function generateCharacterPortrait(object $board, object $card): object {
    $session = $this->prepareSession($board);
    $bible = trim((string) ($card->get('overrides')->value ?: $card->get('bible_snapshot')->value));
    $project_bible = trim((string) $board->get('character_bible')->value);
    $prompt = implode("\n\n", [
      'Create a faithful visual reference portrait of the named character. Treat the character bible as the source of truth. Preserve every stated physical trait, age, clothing item, color, accessory, and distinguishing feature. Do not substitute a generic design, omit defining details, or add conflicting traits. Show one character only, full head and upper body, face clearly visible, neutral background, no text.',
      'CHARACTER NAME: ' . $card->label(),
      'CANONICAL PROJECT CHARACTER BIBLE:\n' . $project_bible,
      'CHARACTER-SPECIFIC BIBLE AND OVERRIDES:\n' . $bible,
      'VISUAL STYLE: ' . (string) $board->get('visual_style')->value,
      trim((string) $board->get('after_prompt')->value) !== '' ? 'ADDITIONAL PROJECT GUIDANCE:\n' . trim((string) $board->get('after_prompt')->value) : '',
    ]);
    $turn = $this->imageGenerator->generate($session, $prompt, (string) $board->get('image_model')->value, NULL, NULL, [
      'aspect_ratio' => '1:1', 'variations' => 1,
      'skip_moderation' => (bool) $board->get('skip_moderation')->value,
    ]);
    $image = $turn->get('image')->entity;
    if ($turn->get('status')->value === 'completed' && $image) {
      $card->set('reference_snapshot', $image->id())->save();
    }
    return $turn;
  }

}
