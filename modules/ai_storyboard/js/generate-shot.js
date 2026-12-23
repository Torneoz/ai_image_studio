(function (Drupal, drupalSettings, once) {
  'use strict';

  function addTextList(parent, values) {
    const list = document.createElement('ul');
    values.filter(Boolean).forEach((value) => {
      const item = document.createElement('li');
      item.textContent = value;
      list.appendChild(item);
    });
    parent.appendChild(list);
  }

  function detailsBox(title, text) {
    const details = document.createElement('details');
    const summary = document.createElement('summary');
    const body = document.createElement('pre');
    summary.textContent = title;
    body.textContent = text;
    details.append(summary, body);
    return details;
  }

  function updateResult(box, data) {
    box.classList.remove('ai-storyboard-render-pending', 'messages--warning', 'messages--status', 'messages--error');
    box.classList.add(data.status === 'completed' ? 'messages--status' : 'messages--error');
    box.replaceChildren();
    const heading = document.createElement('h2');
    heading.textContent = data.status === 'completed' ? Drupal.t('Keyframe generated') : Drupal.t('Keyframe generation failed');
    box.appendChild(heading);
    if (data.status === 'completed' && data.image) {
      const image = document.createElement('img');
      image.src = data.image;
      image.alt = data.shot || '';
      box.appendChild(image);
    }
    if (data.status !== 'completed') {
      if (data.failure_reason) {
        const explanation = document.createElement('p');
        explanation.className = 'ai-storyboard-render-reason';
        explanation.textContent = `${Drupal.t('Why it was rejected')}: ${data.failure_reason}`;
        box.appendChild(explanation);
      }
      addTextList(box, [
        data.error ? `${Drupal.t('Error')}: ${data.error}` : Drupal.t('The render ended without a provider error message.'),
        data.exception_class ? `${Drupal.t('Exception type')}: ${data.exception_class}` : '',
        data.failure_type ? `${Drupal.t('Failure type')}: ${data.failure_type}` : '',
        data.http_status ? `${Drupal.t('HTTP status')}: ${data.http_status}` : '',
        data.provider_code ? `${Drupal.t('Provider code')}: ${data.provider_code}` : '',
        data.provider_type ? `${Drupal.t('Provider error type')}: ${data.provider_type}` : '',
        data.provider_param ? `${Drupal.t('Provider parameter')}: ${data.provider_param}` : '',
        data.request_id ? `${Drupal.t('Provider request ID')}: ${data.request_id}` : '',
        data.safety_categories ? `${Drupal.t('Safety categories')}: ${data.safety_categories}` : '',
      ]);
      if (data.prompt) {
        box.appendChild(detailsBox(Drupal.t('Prompt used for the failed render'), data.prompt));
      }
      return;
    }
    const cost = data.cost === null
      ? Drupal.t('Cost unavailable')
      : `${data.cost_source === 'reported' ? Drupal.t('Provider-reported') : Drupal.t('Estimated')} · $${Number(data.cost).toFixed(6)} USD`;
    addTextList(box, [
      `${Drupal.t('Shot')}: ${data.shot || ''}`,
      `${Drupal.t('Provider')}: ${data.provider || ''}`,
      `${Drupal.t('Model')}: ${data.model || ''}`,
      `${Drupal.t('Cost')}: ${cost}`,
      `${Drupal.t('Output')}: ${data.aspect_ratio || 'auto'} · ${data.resolution || '1K'} · ${data.format || 'PNG'}`,
      data.duration_ms ? `${Drupal.t('Render time')}: ${(data.duration_ms / 1000).toFixed(1)} s` : '',
      data.request_id ? `${Drupal.t('Provider request')}: ${data.request_id}` : '',
    ]);
    if (data.prompt) {
      box.appendChild(detailsBox(Drupal.t('Prompt used for this render'), data.prompt));
    }
  }

  Drupal.behaviors.aiStoryboardGenerateShot = {
    attach(context) {
      once('ai-storyboard-render-poll', '.ai-storyboard-render-pending', context).forEach((box) => {
        const url = drupalSettings.aiStoryboardGenerateShot && drupalSettings.aiStoryboardGenerateShot.statusUrl;
        if (!url) {
          return;
        }
        let failures = 0;
        const poll = () => {
          fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then((response) => {
              if (!response.ok) {
                throw new Error(`${response.status} ${response.statusText}`);
              }
              return response.json();
            })
            .then((data) => {
              failures = 0;
              if (data.status === 'queued' || data.status === 'processing' || data.status === 'pending') {
                window.setTimeout(poll, 2500);
                return;
              }
              updateResult(box, data);
            })
            .catch(() => {
              failures += 1;
              if (failures < 12) {
                window.setTimeout(poll, Math.min(15000, failures * 1500));
                return;
              }
              box.classList.remove('ai-storyboard-render-pending');
              box.classList.remove('messages--warning', 'messages--status');
              box.classList.add('messages--error');
              const heading = document.createElement('h2');
              heading.textContent = Drupal.t('Could not check keyframe status');
              const message = document.createElement('p');
              message.textContent = Drupal.t('The render may still be running. Reload this page to check the saved result and provider error details.');
              box.replaceChildren(heading, message);
            });
        };
        window.setTimeout(poll, 1500);
      });
    },
  };
}(Drupal, drupalSettings, once));
