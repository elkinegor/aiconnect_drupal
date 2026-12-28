<?php

namespace Drupal\aiconnect\Controller;

use Symfony\Component\HttpFoundation\Response;

/**
 * The return page of the chat's web sign ins.
 *
 * The OpenRouter or TensorPass sign in window comes back here with its code,
 * and aiconnect-callback.js hands the code to the page that opened the window,
 * then closes it. The page is served bare, without the theme, as the static
 * sign-in.html of the WordPress plugin is.
 */
final class SignInController {

  /**
   * Returns the return page.
   */
  public function page(): Response {
    // The return page's script, from the same folder and release as the chat's.
    $script = aiconnect_script_base() . '/aiconnect-callback.js';
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
      . '<meta name="viewport" content="width=device-width, initial-scale=1">'
      . '<meta name="robots" content="noindex, nofollow">'
      . '<meta name="referrer" content="no-referrer">'
      . '<title>Signing in</title>'
      . '<script src="' . htmlspecialchars($script, ENT_QUOTES) . '" defer></script>'
      . '</head><body></body></html>';
    return new Response($html, 200, [
      'Content-Type' => 'text/html; charset=utf-8',
      'Cache-Control' => 'no-store',
      'X-Robots-Tag' => 'noindex, nofollow',
    ]);
  }

}
