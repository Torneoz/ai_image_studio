(function (Drupal, drupalSettings, once) {
  Drupal.behaviors.aiNarrationCharacterCounter = {
    attach(context) {
      once('ai-narration-character-counter', '[data-ai-narration-text]', context).forEach((textarea) => {
        const update = () => {
          const counter = document.querySelector('[data-ai-narration-character-count]');
          if (counter) {
            counter.textContent = String(Array.from(textarea.value).length);
          }
          const estimate = document.querySelector('[data-ai-narration-estimate]');
          if (estimate) {
            const settings = drupalSettings.aiNarration || {};
            const limit = Math.max(100, Number(settings.estimateLimit) || 4096);
            const model = document.querySelector('[data-ai-narration-model-select]');
            const modelLimit = settings.modelCharacterLimits?.[model?.value];
            const size = modelLimit ? Math.min(limit, Number(modelLimit)) : limit;
            const characters = Array.from(textarea.value.trim()).length;
            const splits = Math.ceil(characters / size);
            const seconds = Math.round(characters / (14 * Math.max(0.25, Number(settings.estimateSpeed) || 1)));
            estimate.textContent = Drupal.t('Estimated splits: @splits · Estimated runtime: @runtime', {
              '@splits': splits,
              '@runtime': Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0'),
            });
          }
        };
        textarea.addEventListener('input', update);
        update();
      });
      once('ai-narration-model-limit', '[data-ai-narration-model-select]', context).forEach((select) => {
        const updateLimit = () => {
          const limit = drupalSettings.aiNarration?.modelCharacterLimits?.[select.value];
          const label = document.querySelector('[data-ai-narration-limit-label]');
          if (label) {
            label.textContent = limit === null || limit === undefined
              ? 'No application limit is available for this provider.'
              : `Model limit: ${Number(limit).toLocaleString()} characters`;
          }
          document.querySelector('[data-ai-narration-text]')?.dispatchEvent(new Event('input'));
        };
        select.addEventListener('change', updateLimit);
        updateLimit();
      });
      once('ai-narration-single-player', '.ai-narration-result audio', context).forEach((player) => {
        player.addEventListener('play', () => {
          document.querySelectorAll('.ai-narration-result audio').forEach((other) => {
            if (other !== player && !other.paused) {
              other.pause();
            }
          });
        });
      });
    },
  };
}(Drupal, drupalSettings, once));
