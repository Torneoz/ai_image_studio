<?php

declare(strict_types=1);

$form = file_get_contents(__DIR__ . '/../src/Form/StoryboardForm.php');
$manager = file_get_contents(__DIR__ . '/../src/Service/StoryboardManager.php');
if (!is_string($form) || !is_string($manager)) {
  throw new RuntimeException('Could not read Scene Card generation sources.');
}
foreach ([
  "'#value' => \$this->t('Generate Scene Cards')",
  "'#title' => \$this->t('Scene Cards')",
  '$this->manager->generateSceneCard($board, $scene)',
] as $required) {
  if (!str_contains($form, $required)) {
    throw new RuntimeException('Scene Cards must expose their own generation action and section.');
  }
}
foreach ([
  "'PROJECT CHARACTER BIBLE: ' . (string) \$storyboard->get('character_bible')->value",
  "'LOCATION BIBLE: ' . \$scene_location",
  "'CHARACTERS PRESENT: ' . implode(\"\\n\", \$character_context)",
  "\$scene->set('scene_card_image', \$image->id())->save();",
] as $required) {
  if (!str_contains($manager, $required)) {
    throw new RuntimeException('Scene Card generation must include character and location context and save its image.');
  }
}

echo "Scene Card generation smoke test passed.\n";
