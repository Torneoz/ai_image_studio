# AI Narration OpenAI Realtime

This optional submodule exposes `gpt-realtime-2.1-mini` as an AI Narration
voice through Drupal AI's provider interface. It reuses the API key selected in
the OpenAI provider settings and sends requests from the server over the
Realtime WebSocket API. Generated 24 kHz PCM audio is wrapped as WAV for the
existing AI Narration file workflow.

Enable this module after `ai_narration` and `ai_provider_openai` are installed
and configured with a direct OpenAI API key. Custom OpenAI-compatible hosts
aren't used by the Realtime wrapper. The model then appears in AI Narration's
voice selection.

The Realtime model may paraphrase or omit supplied text. Review generated audio
for script accuracy before publishing narration that must be verbatim. The
voice list is limited to voices currently documented for Realtime.
