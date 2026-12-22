<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

/** A command cannot continue. The message is written for the terminal and holds no private data. */
final class CliFailure extends \RuntimeException {
}
