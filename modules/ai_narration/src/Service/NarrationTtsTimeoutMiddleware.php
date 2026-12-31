<?php

declare(strict_types=1);

namespace Drupal\ai_narration\Service;

use Psr\Http\Message\RequestInterface;

/**
 * Extends HTTP timeouts only for known text-to-speech endpoints.
 */
final class NarrationTtsTimeoutMiddleware {

  /**
   * Creates middleware for Guzzle's shared handler stack.
   */
  public function __invoke(): callable {
    return static function (callable $handler): callable {
      return static function (RequestInterface $request, array $options) use ($handler) {
        $path = $request->getUri()->getPath();
        $isTtsRequest = preg_match('#/(?:audio/speech|tts)(?:/|$)#i', $path)
          || preg_match('#/text-to-speech(?:/|$)#i', $path)
          || preg_match('#/models/gemini-[^/]*-tts(?:-preview)?(?::|/|$)#i', $path);
        if ($isTtsRequest) {
          foreach (['timeout', 'read_timeout'] as $key) {
            if (!isset($options[$key]) || (float) $options[$key] > 0) {
              $options[$key] = max(900, (float) ($options[$key] ?? 0));
            }
          }
        }
        return $handler($request, $options);
      };
    };
  }

}
