<?php

declare(strict_types=1);

/** Static checks for provider-independent final narration speed. */
$root = dirname(__DIR__);
$generator = file_get_contents($root . '/src/Service/NarrationGenerator.php');
$project = file_get_contents($root . '/src/Entity/NarrationProject.php');
$project_form = file_get_contents($root . '/src/Form/NarrationProjectForm.php');
$chapter_form = file_get_contents($root . '/src/Form/NarrationChapterForm.php');
$generate_form = file_get_contents($root . '/src/Form/NarrationGenerateForm.php');
$install = file_get_contents($root . '/ai_narration.install');

$checks = [
  str_contains($generator, "'atempo=' . number_format(\$speed"),
  str_contains($generator, "\$parameters['render_speed'] ?? 1"),
  str_contains($project, "\$fields['render_speed']"),
  str_contains($project_form, "'render_speed'"),
  str_contains($chapter_form, "'render_speed' => \$settings['render_speed']"),
  str_contains($chapter_form, "'render_speed' => \$settings['render_speed'] ??"),
  str_contains($generate_form, "'render_speed' => \$form_state->getValue('render_speed')"),
  str_contains($install, 'function ai_narration_update_10012'),
];

if (in_array(FALSE, $checks, TRUE)) {
  fwrite(STDERR, "Final narration speed checks failed.\n");
  exit(1);
}

print "Final narration speed checks passed; no provider calls made.\n";
