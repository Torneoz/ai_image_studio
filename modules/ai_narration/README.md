# AI Narration

AI Narration adds a small, provider-neutral text-to-speech workflow to AI Image Studio.

## Design

The module deliberately delegates voice selection and synthesis to Drupal AI's
`text_to_speech` operation. This keeps API keys, provider-specific voice lists,
and provider transport behavior in the provider modules where they belong.

`NarrationGenerator` is the reusable application boundary: it validates the
selected provider/voice, invokes the operation, checks that audio was returned,
and persists a managed permanent file in `public://ai-narration`. Chapter
generation uses Drupal's Batch API, like Storyboard MP4 rendering. It processes
one sentence-aligned segment per batch step, reports segment progress in the
batch screen, then assembles the final result. Each provider request can use up
to 900 seconds of PHP execution time, subject to hosting and proxy limits.

Narration projects own a voice selection and an explicit per-request character
limit. Chapters are ordered records belonging to a project and retain their
source text, generation state, errors, and generated chunk files. Always set
the project limit at or below the provider limit. `NarrationTextChunker` only
splits between complete sentences and never divides a word. If one sentence is
longer than the effective provider limit, generation stops with an explanation
so the script can be revised without silently changing its wording.

When AI Storyboard is installed, users with **Administer AI Narration** can
start a Narration chapter from a translated Storyboard. The chapter is
pre-filled with that translation’s title and script, and retains the target
Storyboard language so **Save to Storyboard** updates the matching translation.
Review the project voice settings and start generation from the chapter form.

## Setup

1. Enable `ai_narration` and a Drupal AI provider supporting `text_to_speech`.
2. Configure the provider and voice in Drupal AI.
3. Grant **Generate AI narration** and visit **Content → AI Narration**.

Generated audio is a permanent managed public file; review public-file and
provider retention policies before using sensitive text.

## Optional OpenAI Realtime support

The nested `ai_narration_openai_realtime` module exposes OpenAI's Realtime
speech model as an additional Drupal AI text-to-speech provider. Enable it when
`ai_provider_openai` is configured with a direct OpenAI API key. The model
appears alongside the other available narration providers. Realtime speech can
deviate from the supplied script, so review the output before publishing.
