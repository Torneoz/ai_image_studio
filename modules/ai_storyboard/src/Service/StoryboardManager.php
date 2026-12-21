<?php

declare(strict_types=1);

namespace Drupal\ai_storyboard\Service;

use Drupal\ai_image_studio\Service\ImageGenerator;
use Drupal\ai_image_studio\Service\SessionMachineName;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Persists shot breakdowns and delegates frame generation to Image Studio. */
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
  public function generateShot(object $storyboard, object $shot, array $badge_settings = []): object {
    $session = $this->prepareSession($storyboard);
    $after_prompt = trim((string) $storyboard->get('after_prompt')->value);
    // Keep character identity near the front so budget compaction cannot drop
    // the canonical bible before the shot-specific visual direction.
    $prompt = StoryboardPromptBudget::fit([
      'Create one production storyboard frame. No text, lettering, borders, split panels, or captions.',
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
    );
    $shot->set('studio_turn_id', $turn->id());
    $shot->set('status', $turn->get('status')->value === 'completed' ? 'generated' : 'draft');
    $shot->save();
    return $turn;
  }

  /** Generates and saves one location reference image on a storyboard scene. */
  public function generateLocationCard(object $storyboard, object $scene): object {
    $session = $this->prepareSession($storyboard);
    $name = trim((string) ($scene->get('source_label')->value ?: $scene->label()));
    $bible = trim((string) ($scene->get('overrides')->value ?: $scene->get('bible_snapshot')->value));
    $parts = [
      'Create one clear visual reference image for a film location. Show the stable geography, architecture, materials, landmarks, and spatial layout described below. Do not include people, text, lettering, borders, or split panels.',
      'LOCATION: ' . $name,
      'LOCATION BIBLE: ' . $bible,
      trim((string) $scene->get('conditions')->value) !== '' ? 'SCENE CONDITIONS: ' . trim((string) $scene->get('conditions')->value) : '',
      trim((string) $scene->get('action')->value) !== '' ? 'SCENE ACTION: ' . trim((string) $scene->get('action')->value) : '',
      'VISUAL STYLE: ' . (string) $storyboard->get('visual_style')->value,
      trim((string) $storyboard->get('after_prompt')->value) !== '' ? 'PROJECT GUIDANCE: ' . trim((string) $storyboard->get('after_prompt')->value) : '',
    ];
    $prompt = StoryboardPromptBudget::fit($parts, (int) $storyboard->get('max_prompt_length')->value ?: 4000);
    $turn = $this->imageGenerator->generate($session, $prompt, (string) $storyboard->get('image_model')->value, NULL, NULL, [
      'aspect_ratio' => (string) $storyboard->get('aspect_ratio')->value,
      'variations' => 1,
      'skip_moderation' => (bool) $storyboard->get('skip_moderation')->value,
    ]);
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
