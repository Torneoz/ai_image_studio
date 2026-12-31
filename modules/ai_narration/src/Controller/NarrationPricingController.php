<?php

declare(strict_types=1);

namespace Drupal\ai_narration\Controller;

use Drupal\ai_narration\Service\NarrationPricing;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Downloads the active Narration pricing data. */
final class NarrationPricingController extends ControllerBase {

  /**
   * Returns the current pricing data as a JSON attachment. */
  public function download(): Response {
    $json = (string) $this->config('ai_narration.settings')->get('pricing_data_json');
    $data = $json !== '' ? NarrationPricing::decode($json) : NarrationPricing::defaultData();
    $response = new Response(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", 200, [
      'Content-Type' => 'application/json; charset=UTF-8',
      'Cache-Control' => 'private, no-store',
      'X-Content-Type-Options' => 'nosniff',
    ]);
    $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'ai-narration-pricing.json'));
    return $response;
  }

}
