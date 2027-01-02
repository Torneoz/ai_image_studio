<?php

declare(strict_types=1);

/** Static smoke checks for translation-specific storyboard MP4 exports. */
$root = dirname(__DIR__);
$entity = file_get_contents($root . '/src/Entity/Storyboard.php');
$export_form = file_get_contents($root . '/src/Form/StoryboardVideoExportForm.php');
$export_controller = file_get_contents($root . '/src/Controller/StoryboardExportController.php');
$install = file_get_contents($root . '/ai_storyboard.install');
$storyboard_form = file_get_contents($root . '/src/Form/StoryboardForm.php');

$checks = [
  str_contains($entity, "\$fields['finished_video']"),
  str_contains($entity, '->setTranslatable(TRUE)'),
  str_contains($entity, 'translatable: TRUE'),
  str_contains($entity, "\$fields['script']"),
  str_contains($entity, "\$fields['audio_media']"),
  str_contains($install, 'function ai_storyboard_update_10031'),
  str_contains(file_get_contents($root . '/src/Entity/StoryboardShot.php'), 'translatable: TRUE'),
  str_contains($entity, 'function getFinishedVideo()'),
  str_contains($export_form, "'#type' => 'checkboxes'"),
  str_contains($export_form, "StoryboardExportController::class . '::renderStep'"),
  str_contains($export_controller, "'langcode' => \$langcode"),
  str_contains($export_controller, "\$translation->set('finished_video'"),
  str_contains($install, 'function ai_storyboard_update_10030'),
  str_contains($storyboard_form, "['language' => \$language]"),
  str_contains($storyboard_form, "content_translation_edit"),
  str_contains($storyboard_form, "'#parents' => ['translation_language']"),
  str_contains($storyboard_form, "\$user_input['translation_language']"),
  str_contains($storyboard_form, "toUrl('edit-form', ['language' => \$language])"),
  str_contains($storyboard_form, "\$form_state->set('storyboard_langcode'"),
  str_contains($storyboard_form, "\$board = \$board->getTranslation(\$langcode)"),
  str_contains($export_controller, 'apad=whole_dur=%.6F,atrim=duration=%.6F'),
];

if (in_array(FALSE, $checks, TRUE)) {
  fwrite(STDERR, "Translation-specific MP4 export checks failed.\n");
  exit(1);
}

print "Translation-specific MP4 export checks passed; no FFmpeg or provider calls made.\n";
