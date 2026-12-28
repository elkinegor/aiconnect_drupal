<?php

namespace Drupal\aiconnect\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The AI Connect chat, as the <aiconnect-chat> element of the Web Components.
 */
#[Block(
  id: 'aiconnect_chat',
  admin_label: new TranslatableMarkup('AI Connect chat'),
  category: new TranslatableMarkup('AI Connect'),
)]
final class ChatBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * The variants of the element.
   */
  public const VARIANTS = ['inline', 'panel', 'popup', 'page'];

  /**
   * The languages the chat speaks; another language gets English.
   */
  public const LOCALES = ['en', 'fr', 'he', 'ar', 'zh'];

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LanguageManagerInterface $languageManager,
    private readonly AccountInterface $currentUser,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('config.factory'),
      $container->get('language_manager'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'variant' => 'popup',
      'heading' => '',
      'launcher_label' => '',
      'placeholder' => '',
      'system' => '',
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function blockForm($form, FormStateInterface $form_state): array {
    $form['variant'] = [
      '#type' => 'select',
      '#title' => $this->t('Variant'),
      '#options' => array_combine(self::VARIANTS, self::VARIANTS),
      '#default_value' => $this->configuration['variant'],
      '#description' => $this->t('popup: a button that opens the chat; inline: the chat in the page; panel: a side panel; page: the whole page.'),
    ];
    foreach (['heading' => $this->t('Heading'), 'launcher_label' => $this->t('Launcher label'), 'placeholder' => $this->t('Placeholder')] as $key => $title) {
      $form[$key] = [
        '#type' => 'textfield',
        '#title' => $title,
        '#default_value' => $this->configuration[$key],
      ];
    }
    $form['system'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Instructions to the model'),
      '#default_value' => $this->configuration['system'],
      '#description' => $this->t('Leave empty to ask the model to answer from the site\'s content and link the pages it uses.'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function blockSubmit($form, FormStateInterface $form_state): void {
    foreach (array_keys($this->defaultConfiguration()) as $key) {
      if ($form_state->hasValue($key)) {
        $this->configuration[$key] = $form_state->getValue($key);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $settings = $this->configFactory->get('aiconnect.settings');
    $variant = in_array($this->configuration['variant'], self::VARIANTS, TRUE) ? $this->configuration['variant'] : 'popup';
    $attributes = array_filter([
      'variant' => $variant,
      'mcp' => Url::fromRoute('aiconnect.mcp', [], ['absolute' => TRUE])->toString(),
      'system' => $this->configuration['system'] !== '' ? $this->configuration['system'] : $this->defaultInstructions(),
      'heading' => $this->configuration['heading'],
      'launcher-label' => $this->configuration['launcher_label'],
      'placeholder' => $this->configuration['placeholder'],
      'locale' => $this->locale(),
      'site-key' => (string) $settings->get('site_key'),
      'dev-id' => (string) $settings->get('dev_id'),
      'sign-in-callback' => Url::fromRoute('aiconnect.sign_in', [], ['absolute' => TRUE])->toString(),
    ], 'strlen');
    // Written even when it is empty, which says that nobody is signed in, so
    // after a sign out the next person in that tab starts with an empty chat.
    $attributes['visitor'] = $this->visitor();

    return [
      '#type' => 'html_tag',
      '#tag' => 'aiconnect-chat',
      '#attributes' => $attributes,
      '#attached' => ['library' => ['aiconnect/elements']],
      '#cache' => [
        'contexts' => ['user', 'languages:language_interface', 'url.site'],
        'tags' => $settings->getCacheTags(),
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    return Cache::mergeContexts(parent::getCacheContexts(), ['user', 'languages:language_interface', 'url.site']);
  }

  /**
   * A hash of the signed in user's ID, or an empty string for an anonymous visitor.
   */
  private function visitor(): string {
    $uid = (int) $this->currentUser->id();
    return $uid === 0 ? '' : substr(hash_hmac('sha256', 'aiconnect-chat-' . $uid, Settings::getHashSalt()), 0, 12);
  }

  /**
   * The instructions the chat gives the model when the block sets none.
   */
  private function defaultInstructions(): string {
    $name = (string) $this->configFactory->get('system.site')->get('name');
    return (string) $this->t("You answer visitors' questions about @site from its pages. Search the site before you answer, and link the pages you use.", ['@site' => $name]);
  }

  /**
   * The chat's language, from the page's interface language.
   */
  private function locale(): string {
    $language = substr($this->languageManager->getCurrentLanguage()->getId(), 0, 2);
    return in_array($language, self::LOCALES, TRUE) ? $language : 'en';
  }

}
