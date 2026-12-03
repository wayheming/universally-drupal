<?php

declare(strict_types=1);

namespace Drupal\universally_drupal\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\universally_drupal\Connection;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides the Universally connection screen in Drupal's administration UI.
 */
final class ConnectionForm extends FormBase {

  /**
   * Constructs the form with the connection service.
   *
   * @param \Drupal\universally_drupal\Connection $connection
   *   OAuth connection and installation state.
   */
  public function __construct(protected Connection $connection) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('universally_drupal.connection'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'universally_drupal_connection';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#cache']['max-age'] = 0;
    $form['description'] = ['#markup' => $this->t('<p>Connect a Universally project to put a language switcher on your public Drupal pages.</p>')];
    $form['actions'] = ['#type' => 'actions'];
    $installation = $this->connection->installation();
    $pending = $this->connection->pending();
    if ($installation !== NULL) {
      $form['status'] = [
        '#markup' => $this->t('<p><strong>Connected</strong> to %project for %domain.</p>', [
          '%project' => $installation['project_name'],
          '%domain' => $installation['domain'],
        ]),
        '#weight' => -5,
      ];
    }
    if ($pending === NULL) {
      $form['actions']['connect'] = [
        '#type' => 'submit',
        '#value' => $installation === NULL ? $this->t('Connect to Universally') : $this->t('Reconnect'),
        '#connection_action' => 'connect',
        '#button_type' => 'primary',
      ];
    }
    else {
      $form['pending'] = [
        '#type' => 'container',
        '#attributes' => ['data-universally-pending' => ''],
        '#weight' => -4,
        'code' => ['#markup' => $this->t('<p>Connection code <strong>@code</strong></p>', ['@code' => $pending['user_code']])],
        'help' => ['#markup' => $this->t('<p>Open Universally and confirm that the code and website match what you see here. Keep this page open while you approve.</p>')],
        'authorize' => Link::fromTextAndUrl(
          $this->t('Open Universally to approve'),
          Url::fromUri($pending['verification_uri_complete'], [
            'attributes' => [
              'target' => '_blank',
              'rel' => 'noopener noreferrer',
              'class' => ['button', 'button--primary'],
            ],
          ])
        )->toRenderable(),
      ];
      $form['#attached']['library'][] = 'universally_drupal/connection';
      $form['#attached']['drupalSettings']['universallyDrupal'] = [
        'pollUrl' => Url::fromRoute('universally_drupal.poll')->toString(),
        'tokenUrl' => Url::fromRoute('system.csrftoken')->toString(),
        'pollAfter' => max(0, $pending['next_poll'] - time()),
      ];
      $form['actions']['check'] = [
        '#type' => 'submit',
        '#value' => $this->t('Check connection'),
        '#connection_action' => 'check',
      ];
      $form['actions']['cancel'] = [
        '#type' => 'submit',
        '#value' => $this->t('Cancel request'),
        '#connection_action' => 'cancel',
      ];
    }
    if ($installation !== NULL) {
      $form['actions']['disconnect'] = [
        '#type' => 'submit',
        '#value' => $this->t('Disconnect'),
        '#connection_action' => 'disconnect',
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $host = strtolower($this->getRequest()->getHost());
    $action = $form_state->getTriggeringElement()['#connection_action'] ?? '';
    if ($action === 'connect') {
      if (!$this->connection->start($host, (string) $this->config('system.site')->get('name'))) {
        $this->messenger()->addError($this->t('Universally could not start a connection. Confirm preview access and try again.'));
      }
    }
    elseif ($action === 'check') {
      $this->reportStatus($this->connection->poll($host));
    }
    elseif ($action === 'cancel' || $action === 'disconnect') {
      $cleared = $this->connection->clear($action === 'disconnect');
      if (!$cleared) {
        $this->messenger()->addWarning($this->t('A connection change is in progress. Try again in a moment.'));
      }
      elseif ($action === 'disconnect') {
        $this->messenger()->addStatus($this->t('Universally disconnected. The script was removed from your public pages.'));
      }
    }
    $form_state->setRedirect('universally_drupal.settings');
  }

  /**
   * Reports the outcome of a manual connection check.
   */
  private function reportStatus(string $status): void {
    $message = match ($status) {
      'connected' => $this->t('Project connected. The switcher can now load on public pages.'),
      'denied' => $this->t('The connection request was denied.'),
      'expired' => $this->t('The connection request expired. Start a new connection to try again.'),
      'failed' => $this->t('Universally could not install the script. Start a new connection to try again.'),
      default => $this->t('Finish approving the request in Universally, then check again.'),
    };
    $this->messenger()->addStatus($message);
  }

}
