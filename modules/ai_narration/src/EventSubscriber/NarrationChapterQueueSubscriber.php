<?php

declare(strict_types=1);

namespace Drupal\ai_narration\EventSubscriber;

use Drupal\ai_image_studio\Service\QueueRunner;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Advances one chapter generation after the browser response has been sent.
 */
final class NarrationChapterQueueSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the chapter generation queue subscriber.
   */
  public function __construct(private readonly QueueRunner $queueRunner) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::TERMINATE => ['onTerminate', -105]];
  }

  /**
   * Processes one queued chapter without delaying the browser response.
   */
  public function onTerminate(TerminateEvent $event): void {
    if ($event->isMainRequest()) {
      $this->queueRunner->runOne('ai_narration_chapter_generation', 1200);
    }
  }

}
