<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Form;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Exception\FeedConfigurationException;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed\Run\RetryLaterException;
use Drupal\commerce_merchant_feed\Run\RunBatch;
use Drupal\commerce_merchant_feed\Run\SyncStore;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms and starts a run (generate, validate, push or purge) as a batch.
 *
 * Services are protected, non-readonly properties so the cached form can be
 * serialized.
 */
class FeedRunForm extends ConfirmFormBase {

  /**
   * The feed runner.
   */
  protected FeedRunner $runner;

  /**
   * The sync store.
   */
  protected SyncStore $syncStore;

  /**
   * The feed.
   */
  protected ?MerchantFeedInterface $feed = NULL;

  /**
   * The pipeline.
   */
  protected string $pipeline = '';

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = new static();
    $form->runner = $container->get('commerce_merchant_feed.runner');
    $form->syncStore = $container->get('commerce_merchant_feed.sync_store');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'commerce_merchant_feed_run';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface|null $commerce_merchant_feed
   *   The feed, from the route.
   * @param string $pipeline
   *   The pipeline, from the route.
   *
   * @return array<mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?MerchantFeedInterface $commerce_merchant_feed = NULL, string $pipeline = ''): array {
    if ($commerce_merchant_feed === NULL || !in_array($pipeline, FeedRunner::PIPELINES, TRUE)) {
      throw new NotFoundHttpException();
    }
    $this->feed = $commerce_merchant_feed;
    $this->pipeline = $pipeline;
    $form = parent::buildForm($form, $form_state);
    $running = $this->runner->getState((string) $commerce_merchant_feed->id(), $pipeline);
    if ($running !== NULL) {
      $form['running'] = [
        '#type' => 'container',
        '#attributes' => ['role' => 'status'],
        'text' => [
          '#markup' => $this->t('A run is already in progress (@processed of about @total variations). Starting again replaces it.', [
            '@processed' => $running->processed,
            '@total' => $running->total,
          ]),
        ],
        '#weight' => -10,
      ];
    }
    if (in_array($pipeline, [FeedRunner::PIPELINE_PUSH, FeedRunner::PIPELINE_GENERATE], TRUE)) {
      $last = $this->runner->getSummary((string) $commerce_merchant_feed->id(), $pipeline);
      $form['allow_mass_delete'] = [
        '#type' => 'checkbox',
        '#title' => $pipeline === FeedRunner::PIPELINE_PUSH
          ? $this->t("Allow deleting more products than the feed's deletion limit")
          : $this->t("Allow publishing files that leave out more products than the feed's deletion limit"),
        '#description' => $pipeline === FeedRunner::PIPELINE_PUSH
          ? $this->t('Only when the products really left the catalog. A push stops instead of deleting most of the catalog, which usually means a permission, pricing or stock setting changed; see the report for why products were left out.')
          : $this->t('Only when the products really left the catalog. Merchant Center removes products missing from a fetched file, so generation keeps the last files instead, which usually means a permission, pricing or stock setting changed; see the report for why products were left out.'),
        // Offered prominently after a run was refused for this reason.
        '#default_value' => FALSE,
        '#weight' => -5,
      ];
      if ($last && empty($last['success']) && str_starts_with((string) ($last['error'] ?? ''), 'Refused to ')) {
        $form['allow_mass_delete']['#description'] = $pipeline === FeedRunner::PIPELINE_PUSH
          ? $this->t('The last push stopped: @reason', ['@reason' => (string) $last['error']])
          : $this->t('The last generation stopped: @reason', ['@reason' => (string) $last['error']]);
      }
    }
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    $label = $this->feed ? $this->feed->label() : '';
    return match ($this->pipeline) {
      FeedRunner::PIPELINE_GENERATE => $this->t('Generate the %label feed files now?', ['%label' => $label]),
      FeedRunner::PIPELINE_VALIDATE => $this->t('Validate the %label feed now?', ['%label' => $label]),
      FeedRunner::PIPELINE_PUSH => $this->t('Push the %label feed to the Merchant API now?', ['%label' => $label]),
      FeedRunner::PIPELINE_STATUS => $this->t('Read the Merchant Center status of the %label products now?', ['%label' => $label]),
      default => $this->t('Delete every product the %label feed pushed from Merchant Center?', ['%label' => $label]),
    };
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    $feed_id = $this->feed ? (string) $this->feed->id() : '';
    return match ($this->pipeline) {
      FeedRunner::PIPELINE_GENERATE => $this->t('Every eligible variation is built and written to new files, which replace the published ones only when the run completes.'),
      FeedRunner::PIPELINE_VALIDATE => $this->t('Every eligible variation is built and checked; nothing is written or sent. The report then shows what would be left out.'),
      FeedRunner::PIPELINE_PUSH => $this->t('New and changed products, and those due a refresh before Google expires them, are sent; unchanged ones are skipped, and products no longer in the feed are deleted from Merchant Center, up to the deletion limit.'),
      FeedRunner::PIPELINE_STATUS => $this->t("Google's verdict on every pushed product (approved, limited, disapproved or pending, with Google's issues) is read and shown in the report. Nothing is changed in Merchant Center."),
      default => $this->formatPlural(array_sum($this->syncStore->counts($feed_id)), 'This deletes 1 product from the Merchant Center data source. It cannot be undone, though a later push sends them again.', 'This deletes @count products from the Merchant Center data source. It cannot be undone, though a later push sends them again.'),
    };
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return match ($this->pipeline) {
      FeedRunner::PIPELINE_GENERATE => $this->t('Generate'),
      FeedRunner::PIPELINE_VALIDATE => $this->t('Validate'),
      FeedRunner::PIPELINE_PUSH => $this->t('Push'),
      FeedRunner::PIPELINE_STATUS => $this->t('Read status'),
      default => $this->t('Delete from Merchant Center'),
    };
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('entity.commerce_merchant_feed.collection');
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    assert($this->feed instanceof MerchantFeedInterface);
    try {
      $state = $this->runner->start($this->feed, $this->pipeline, FALSE, (bool) $form_state->getValue('allow_mass_delete'));
    }
    catch (FeedConfigurationException | RetryLaterException $e) {
      $this->messenger()->addError($this->t('The run could not start: @reason', ['@reason' => $e->getMessage()]));
      return;
    }
    $batch = (new BatchBuilder())
      ->setTitle($this->getQuestion())
      ->setInitMessage($this->t('Starting…'))
      ->setProgressMessage('')
      ->setErrorMessage($this->t('The run stopped with an error.'))
      ->addOperation([RunBatch::class, 'process'], [$state->feedId, $state->pipeline, $state->runId])
      ->setFinishCallback([RunBatch::class, 'finished']);
    batch_set($batch->toArray());
    $form_state->setRedirect($this->pipeline === FeedRunner::PIPELINE_PURGE ? 'entity.commerce_merchant_feed.collection' : 'commerce_merchant_feed.report', $this->pipeline === FeedRunner::PIPELINE_PURGE ? [] : ['commerce_merchant_feed' => $state->feedId]);
  }

}
