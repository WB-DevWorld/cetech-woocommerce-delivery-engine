<?php

declare(strict_types=1);

namespace {
	if ( ! class_exists( 'wpdb', false ) ) {
		/** The few native `wpdb` members the operation connection factory reads. */
		class wpdb {
			public string $options;
			public string $charset = 'utf8mb4';
			public string $collate = '';
			public bool $suppress_errors = false;
			/** @var list<string> */
			public array $queries = [];
			public ?\Closure $rewrite = null;

			public function __construct( public \mysqli $dbh, public string $prefix ) {
				$this->options = $prefix . 'options';
			}

			/** @return array{0:string,1:int|null,2:string|null,3:bool} */
			public function parse_db_host( string $host ): array {
				[ $name, $port ] = explode( ':', $host ) + [ 1 => null ];
				return [ $name, null === $port ? null : (int) $port, null, false ];
			}

			public function suppress_errors( bool $suppress = true ): bool {
				$before = $this->suppress_errors;
				$this->suppress_errors = $suppress;
				return $before;
			}

			public function get_row( string $sql, string $output = 'OBJECT' ): ?array {
				$this->queries[] = $sql;
				return $this->dbh->query( null === $this->rewrite ? $sql : ( $this->rewrite )( $sql ) )->fetch_assoc();
			}
		}
	}
}

namespace CetechDeliveryEngine\Tests\Support\Operation {
	/** What a db.php drop-in such as Query Monitor installs: a subclass of `wpdb`. */
	final class AdapterProofWpdb extends \wpdb {
	}
}
