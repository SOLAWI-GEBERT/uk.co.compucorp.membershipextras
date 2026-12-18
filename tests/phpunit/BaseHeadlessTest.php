<?php

use Civi\Test\HeadlessInterface;
use Civi\Test\TransactionalInterface;

abstract class BaseHeadlessTest extends PHPUnit\Framework\TestCase implements
  HeadlessInterface, TransactionalInterface {

  /**
   * Extensions this fork works together with. They are installed for the
   * tests if they lie next to this extension.
   */
  const COMPANION_EXTENSIONS = ['org.project60.sepa', 'org.stadtlandbeides.itemmanager'];

  public function setUpHeadless() {
    $builder = \Civi\Test::headless();
    $companions = self::availableCompanions();
    if (!empty($companions)) {
      $builder->install($companions);
    }

    return $builder->installMe(__DIR__)->apply();
  }

  /**
   * @return string[]
   */
  public static function availableCompanions() {
    $extensionsDir = dirname(__DIR__, 3);

    return array_values(array_filter(self::COMPANION_EXTENSIONS, function ($key) use ($extensionsDir) {
      return is_file("$extensionsDir/$key/info.xml");
    }));
  }

  protected function requireCompanion($key) {
    if (!in_array($key, self::availableCompanions())) {
      $this->markTestSkipped("Extension $key is not available.");
    }
  }

}
