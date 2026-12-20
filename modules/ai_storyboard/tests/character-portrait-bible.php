<?php

declare(strict_types=1);

$manager = file_get_contents(__DIR__ . '/../src/Service/StoryboardManager.php');
if (!is_string($manager)) {
  throw new RuntimeException('Could not read StoryboardManager.');
}
foreach ([
  "'CANONICAL PROJECT CHARACTER BIBLE:\\n' . \$project_bible",
  "'CHARACTER-SPECIFIC BIBLE AND OVERRIDES:\\n' . \$bible",
  'Preserve every stated physical trait, age, clothing item, color, accessory, and distinguishing feature.',
  '$card->set(\'reference_snapshot\', $image->id())->save();',
] as $required) {
  if (!str_contains($manager, $required)) {
    throw new RuntimeException('Character portrait generation is missing required bible guidance.');
  }
}

echo "Character portrait bible smoke test passed.\n";
