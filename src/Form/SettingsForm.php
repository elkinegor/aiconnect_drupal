<?php

namespace Drupal\aiconnect\Form;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * The site key and the Developer ID, written on every chat of the site.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * A TensorPass site key: tpk_ and 24 more characters.
   */
  public const SITE_KEY_FORMAT = '/^tpk_[A-Za-z0-9_-]{24}$/';

  /**
   * A Solana or a Bitcoin address, as the WordPress plugin accepts it.
   */
  public const DEV_ID_FORMAT = '/^([1-9A-HJ-NP-Za-km-z]{32,44}|bc1[02-9ac-hj-np-z]{8,87}|BC1[02-9AC-HJ-NP-Z]{8,87}|[13][1-9A-HJ-NP-Za-km-z]{25,34})$/';

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'aiconnect_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['aiconnect.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('aiconnect.settings');
    $form['site_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('TensorPass site key'),
      '#default_value' => $config->get('site_key'),
      '#placeholder' => 'tpk_',
      '#attributes' => ['spellcheck' => 'false', 'autocomplete' => 'off'],
      '#description' => $this->t('Every site needs its key. It gives a visitor without AI Wallet 3 free answers in 24 hours and the TensorPass sign in, and lists the site in Explore in the TensorPass app. Without a key, the chat offers OpenRouter alone to those visitors. <a href=":url">Get the key for this site.</a>', [':url' => 'https://plan.tensorpass.app/sites']),
    ];
    $form['dev_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Developer ID'),
      '#default_value' => $config->get('dev_id'),
      '#attributes' => ['spellcheck' => 'false', 'autocomplete' => 'off'],
      '#description' => $this->t('The Solana or Bitcoin address of the developer who set up this chat. <a href=":url">Check an address and its earnings.</a>', [':url' => 'https://plan.tensorpass.app/developers']),
    ];
    $form['script_base'] = [
      '#type' => 'url',
      '#title' => $this->t('Folder of the chat scripts'),
      '#default_value' => $config->get('script_base'),
      '#required' => TRUE,
      '#description' => $this->t('jsDelivr by default. To serve the scripts from this site, copy <code>dist/</code> of the npm package <code>@tensorpass/aiconnect-elements</code> to a public folder and give its address. Copy the whole folder of one release, since the chat loads its other files from the same place.'),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $site_key = trim((string) $form_state->getValue('site_key'));
    if ($site_key !== '' && !preg_match(self::SITE_KEY_FORMAT, $site_key)) {
      $form_state->setErrorByName('site_key', $this->t('A TensorPass site key starts with tpk_ and has 28 characters.'));
    }
    $dev_id = trim((string) $form_state->getValue('dev_id'));
    if ($dev_id !== '' && !preg_match(self::DEV_ID_FORMAT, $dev_id)) {
      $form_state->setErrorByName('dev_id', $this->t('A developer ID is a Solana or a Bitcoin address.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('aiconnect.settings')
      ->set('site_key', trim((string) $form_state->getValue('site_key')))
      ->set('dev_id', trim((string) $form_state->getValue('dev_id')))
      ->set('script_base', rtrim(trim((string) $form_state->getValue('script_base')), '/'))
      ->save();
    // The library definition carries the script's address.
    Cache::invalidateTags(['library_info']);
    parent::submitForm($form, $form_state);
  }

}
