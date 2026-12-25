<?php
declare(strict_types=1);
namespace CetechDeliveryEngine\Bootstrap;
/** Saved business records survive an uninstall, unless an administrator confirmed a full delete within the last 24 hours. */
final class Uninstaller {
 public const DELETE_DATA_OPTION = 'cetech_de_delete_data_on_uninstall';
 public static function uninstall(): void {
  if (null !== FullDelete::expires_at()) { FullDelete::run(); return; }
  if (!DataLifecycleManifest::supports_uninstall_intent(get_option(self::DELETE_DATA_OPTION, 0))) { return; }
  if (DataLifecycleBootstrap::load()) { DataLifecycleUninstallExecutor::run(); }
 }
}
