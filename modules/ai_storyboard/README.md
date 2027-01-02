# AI Storyboard

AI Storyboard turns a script into editable, production-aware shots and sends
individual frame prompts through AI Image Studio. It is an optional submodule
of AI Image Studio.

## Product direction

The first release implements the foundation: structured AI breakdown,
editable continuity and character prompt bibles, production fields, shot timing and status, and
versioned frame generation backed by AI Image Studio. Generate All uses the
existing AI Image Studio Bulk Jobs facility for per-shot progress, results,
and error reporting. Generated keyframes can also be animated independently or
used in consecutive pairs to create configurable in-fill video sequences through
the same Bulk Jobs facility. Animatics, PDF/CSV
exports, annotations, and guest approval links are
the next logical increments.

## Usage

Use **AI Storyboards → Script writer** to develop a creative brief into an
outline, draft a screenplay from outline or notes, or revise existing text with
focused instructions. Save screenplay drafts as owned Script entities and
reopen them from **Saved scripts**; each document keeps its creative brief,
source text, writing direction, model, screenplay, and prepared narration text.
You can also choose a project to copy the screenplay there; script writing does
not automatically rebuild shots, so production breakdown remains an explicit
next step in that project.

Each Storyboard project owns its saved ScriptWriter documents. The project keeps
the selected document as its current script source, and saving the project script
updates that linked document. ScriptWriter can open the current document or
attach another saved draft to the project; earlier attached drafts remain
available in the project’s saved-script list.

Enable the module, grant **Access AI Storyboard**, then visit:

`/admin/content/ai-storyboard`

Create a project, paste a script, select configured chat and image models, and
run the breakdown. Review and edit each shot before generating frames because
provider calls may incur charges.

The Storyboards list provides a **View** operation for a read-only presentation
of the project. Its **Display only** entity view mode is also available to
Views and other entity-rendering contexts. Its visible fields are defined in
the module's Storyboard display configuration.

The project’s **YouTube reference** section can extract a full transcript into
the Script field through Gemini. **Extract Source Audio** downloads an audio-only
MP3 from a public, accessible YouTube video and stores it privately in the
project’s **Script Source Audio** file field. This action requires current
`yt-dlp` and `ffmpeg` executables on the Drupal host. Videos requiring
authentication or otherwise inaccessible to the server are not supported by
this extraction path.

The project action **Upload to YouTube** sends the last saved MP4 to the
authorized channel. YouTube uploads require OAuth credentials with the
`https://www.googleapis.com/auth/youtube.upload` scope. A YouTube API key only
supports public-data requests and cannot authorize an upload. Configure
`YOUTUBE_OAUTH_CLIENT_ID`, `YOUTUBE_OAUTH_CLIENT_SECRET`, and
`YOUTUBE_OAUTH_REFRESH_TOKEN` in the Drupal environment. The upload form starts
with private visibility and lets the editor choose private, unlisted, or
public. The refresh token must be issued for the same OAuth client with the
YouTube upload scope. See Google's
[YouTube authorization guide](https://developers.google.com/youtube/data/guides/authentication)
and [video upload guide](https://developers.google.com/youtube/data/guides/uploading_a_video).
It uses YouTube's resumable `videos.insert` upload flow.

Rebuilds request only new or materially changed Scenes/Shots using existing
record IDs. Blank or omitted fields preserve stored content. Unchanged records
are not saved again, and omitted records are retained rather than deleted.
Changed shots keep their generated media but return to Draft for review;
unchanged shots retain approvals. Library and speaker links are preserved.
Scene numbers remain stable; shot positions control ordering. Legacy responses
without IDs can match a unique title; ambiguous suggestions create new records
instead of overwriting one. The AI still reads the complete script: this is
incremental application, not yet scene-by-scene AI processing. Concurrent edits
to project, Scene or Shot content cause the result to be rejected.

Under **AI Storyboards → Storyboard settings**, the **Script breakdown timeout**
defaults to 300 seconds (configurable from 30 to 480). This overrides the standard
Drupal AI HTTP client timeout only for script breakdowns; global AI settings are
unchanged. Provider-specific transports and hosting limits may impose separate
limits. Failed requests preserve existing shots and bibles and are not retried
automatically. Use **Rebuild shots from script** to retry after changing settings.

## Views integration

The module also supplies editable demo Views for **Locations**, **Characters**,
**Scenes**, and **Project Characters** under **AI Image Studio → Views**.
All base fields, filters, sorts and forward entity-reference relationships are
available. Projects have reverse relationships to their Scenes and Characters;
Scenes relate to their Shots. Scene and cast queries retain project ownership
checks. Update 10009 installs missing demo Views without overwriting existing
customizations.

Views can use **AI Storyboards** or **AI Storyboard shots** as base data
sources. Project views can relate to their shots, owners, and linked Image
Studio sessions. Shot views expose all production fields and can relate to
their project and generated Image Studio turn. Views queries enforce the same
owner-based access rules as the storyboard workspace.

Use **After prompt** for a final instruction that must be appended to every
frame prompt. This is useful for project-wide visual corrections or constraints
that should also apply when individual shots are regenerated.

Generated frames can be exported from the storyboard workspace as an ordered
ZIP image collection with a JSON shot manifest, or as an MP4 animatic. The MP4
uses each shot's configured duration, includes audio from generated video clips,
and mixes in the project's selected Audio media item when present. For still
frame-only exports, shot durations are spread across the selected audio's full
duration so the final frame remains visible until the soundtrack ends. It
requires FFmpeg and FFprobe on the server. Dialogue can also be downloaded as
an SRT subtitle file and is embedded as a selectable subtitle track in the MP4
when available. Subtitle timing is estimated from shot durations, or spread
over the timeline when using screenplay dialogue as a fallback; it is not
aligned against the spoken audio.

## Reusable Locations, Characters and Scenes

- **Location library:** stable geography, architecture, materials, landmarks and
  reference images. Keep temporary weather/time/lighting in the Scene instead.
- **Character library:** canonical appearance, wardrobe, identity, voice
  description and reference images. Grant **Manage shared Storyboard Characters
  and Locations** to library editors; ordinary storyboard users can select and
  read library records without editing them.
- **Project characters:** a named cast member referencing a library Character,
  with a pinned version and project-specific appearance/voice overrides.
- **Scenes:** project-owned dramatic units with a scene number, script excerpt,
  pinned Location, location overrides, conditions, action/beats, selected project
  Characters and temporary character states. Use **Copy scene to a project** to
  reuse its setup without linking two productions' mutable scene state. Select
  the destination project and its cast separately; shots are not copied.
- **Shots:** ordered coverage within a Scene, optionally referencing a project
  Character as the dialogue speaker. Multiple speakers can still be identified
  in the dialogue text.

Every library save creates a new revision. A project use stores the selected
revision plus snapshots of its name, bible, voice and reference image IDs.
Library edits never silently change those snapshots. Edit the Scene or project
Character to select a historical version or explicitly refresh to the latest;
overrides remain unchanged. Library deletion is deliberately unavailable in the
UI to protect production references.

Create shared entries from **AI Storyboards → Location library / Character
library**, then manage Scenes and cast from the project's **Scenes and
characters** section. New script breakdowns draft Scenes and scene-local
Location Bibles. AI does not create or modify shared library entries: review
the draft and add reusable facts to the library yourself. Rebuilding shots
matches existing Scenes by stable ID and applies nonblank changes while
preserving their library selections and cast. It never
adds an inferred location override to a Scene with a chosen library Location.
Review those Scenes when the script changes.
Existing shots migrate into Scenes by project and scene number; existing
project bibles and generated media are preserved.

Both frame and video generation include pinned Location/Character prompts and
Scene overrides. Reference images are passed to frame generation for models
supporting AIIS multi-image input; other models receive the bible text. Video
generation uses the generated keyframe(s) as its visual references and the
same narrative text, including voice direction. A voice prompt does not clone
a voice or guarantee speaker identity. Bridge mode only pairs keyframes within
the same Scene; use animate mode at scene boundaries.

## Development checks

After applying database updates on a development site, run:

```sh
drush php:script web/modules/contrib/ai_image_studio/modules/ai_storyboard/tests/narrative-smoke.php
```

The suite exercises revisions, pinned text/images, forms, Views, ownership and
bridge boundaries. Its database fixtures are rolled back and it makes no paid
generation requests. An expected cross-project reference exception is logged
during the negative access test.
