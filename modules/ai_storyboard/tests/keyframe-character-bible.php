<?php

declare(strict_types=1);

$manager = file_get_contents(__DIR__ . '/../src/Service/StoryboardManager.php');
if (!is_string($manager)) {
  throw new RuntimeException('Could not read StoryboardManager.');
}
$bible = strpos($manager, "'CHARACTER BIBLE — use these canonical identities for every character shown.");
$shot = strpos($manager, "'THIS SHOT: ' . \$shot->get('image_prompt')->value");
if ($bible === FALSE || $shot === FALSE || $bible >= $shot) {
  throw new RuntimeException('The canonical character bible must be included ahead of shot-specific prompt context.');
}

echo "Keyframe character bible smoke test passed.\n";
