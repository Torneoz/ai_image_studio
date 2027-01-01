(function (Drupal, drupalSettings, once) {
  const languageWords = {
    en: new Set('the and is of to in that it for with this was are as be by from or on an have has had not but they their them his her she he we you your what when where who which one all can will would there been were into than then because while about after before over under more most some such each every no if do does did said use make made this those these'.split(' ')),
    fr: new Set('le la les de des du et est que une un pour dans avec ce qui pas plus au aux sur par son sa ses cette ces comme mais elle il nous vous leur leurs aussi être avoir été sont tout tous'.split(' ')),
    es: new Set('el la los las de del y que es una un para en con por como pero su sus se lo le al este esta estos estas también más muy todo todos ella él nosotros ustedes ser estar tener hay son fue'.split(' ')),
    de: new Set('der die das den dem des ein eine einer und ist zu in von mit auf für nicht als auch im am an aus bei sich sein haben wird werden war sind nach über unter diese dieser dieses aber oder wie was wer'.split(' ')),
    it: new Set('il lo la i gli le di del della e che è un una per in con su da non come ma più questo questa sono essere avere anche nel nella alla al degli loro'.split(' ')),
    pt: new Set('o a os as de do da dos das e que é um uma para em com por como mas seu sua se no na não mais muito este esta também são ser ter foi'.split(' ')),
    nl: new Set('de het een en van in is dat op te voor met niet zijn voor als aan ook om deze dit die maar meer hun uit bij naar wat hebben wordt'.split(' ')),
  };

  const languageNames = {
    en: 'English', fr: 'French', es: 'Spanish', de: 'German',
    it: 'Italian', pt: 'Portuguese', nl: 'Dutch',
  };

  function detectedLanguage(value) {
    const text = value.slice(0, 6000);
    const scriptChecks = [
      [/[\u3040-\u30ff]/u, 'Japanese', 'ja'],
      [/[\uac00-\ud7af]/u, 'Korean', 'ko'],
      [/[\u4e00-\u9fff]/u, 'Chinese', 'zh'],
      [/[\u0600-\u06ff]/u, 'Arabic', 'ar'],
      [/[\u0590-\u05ff]/u, 'Hebrew', 'he'],
      [/[\u0370-\u03ff]/u, 'Greek', 'el'],
      [/[\u0900-\u097f]/u, 'Hindi', 'hi'],
      [/[\u0400-\u04ff]/u, 'Russian', 'ru'],
    ];
    for (const [pattern, name, code] of scriptChecks) {
      if (pattern.test(text)) {
        return Drupal.t('Detected language (approximate): @language (@code)', {
          '@language': name,
          '@code': code,
        });
      }
    }

    const words = text.toLowerCase().match(/\p{L}+/gu) || [];
    if (words.length < 8) {
      return Drupal.t('Detected language (approximate): not enough text yet');
    }
    const scores = Object.fromEntries(Object.entries(languageWords).map(([code]) => [code, 0]));
    words.forEach((word) => {
      Object.entries(languageWords).forEach(([code, commonWords]) => {
        if (commonWords.has(word)) {
          scores[code] += 1;
        }
      });
    });
    const [code, score] = Object.entries(scores).sort((left, right) => right[1] - left[1])[0];
    if (score < 3) {
      return Drupal.t('Detected language (approximate): undetermined');
    }
    return Drupal.t('Detected language (approximate): @language (@code)', {
      '@language': languageNames[code],
      '@code': code,
    });
  }

  Drupal.behaviors.aiNarrationCharacterCounter = {
    attach(context) {
      once('ai-narration-character-counter', '[data-ai-narration-text]', context).forEach((textarea) => {
        const update = () => {
          const counter = document.querySelector('[data-ai-narration-character-count]');
          if (counter) {
            counter.textContent = String(Array.from(textarea.value).length);
          }
          const detected = document.querySelector('[data-ai-narration-detected-language]');
          if (detected) {
            detected.textContent = detectedLanguage(textarea.value.trim());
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
