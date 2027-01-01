<?php

declare(strict_types=1);

$manager = file_get_contents(__DIR__ . '/../src/Service/StoryboardManager.php');
$narrative = file_get_contents(__DIR__ . '/../src/Service/NarrativeContext.php');
if (!is_string($manager) || !is_string($narrative)) {
  throw new RuntimeException('Could not read keyframe prompt sources.');
}
$cards = strpos($manager, "'CHARACTER DESIGN SOURCE: Use the Character Cards supplied for the characters visible in this shot");
$full_bible = strpos($manager, "'CHARACTER BIBLE — use these canonical identities for every character shown.");
$shot = strpos($manager, "'THIS SHOT: ' . \$shot->get('image_prompt')->value");
if ($cards === FALSE || $shot === FALSE || $cards >= $shot || $full_bible !== FALSE) {
  throw new RuntimeException('Keyframe prompts must use shot Character Cards instead of the full Character Bible.');
}
foreach (["'CHARACTER CARD: '", "'CHARACTER CARD DESCRIPTION'", "'CHARACTER CARD OVERRIDES'"] as $card_detail) {
  if (!str_contains($narrative, $card_detail)) {
    throw new RuntimeException('Shot Character Cards must contribute their pinned description and project overrides.');
  }
}
if (!str_contains($narrative, "getStorage('ai_storyboard_cast')->loadByProperties")
  || !str_contains($narrative, '$matches_visible_list = isset($visible_names[mb_strtolower($name)])')
  || !str_contains($narrative, '$matches_visual_prompt = !$visible_names')) {
  throw new RuntimeException('Project Character Cards must be resolved from the shot visible-character names.');
}

echo "Keyframe Character Card prompt smoke test passed.\n";
