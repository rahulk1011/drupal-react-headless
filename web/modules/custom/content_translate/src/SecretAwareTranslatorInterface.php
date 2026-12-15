<?php

declare(strict_types=1);

namespace Drupal\content_translate;

/**
 * Optional interface for providers whose settings contain secrets.
 *
 * Secret fields are rendered as password inputs. Password inputs are always
 * empty when a form is rebuilt, so the settings forms keep the stored value
 * when the submitted value is blank instead of wiping the key.
 */
interface SecretAwareTranslatorInterface {

  /**
   * Returns the provider configuration keys that hold secrets.
   *
   * @return string[]
   *   Configuration keys, e.g. ['api_key'].
   */
  public function getSecretConfigKeys(): array;

}
