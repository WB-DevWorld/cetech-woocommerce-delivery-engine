<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\ProductMessage;

/** What a product message is about. It decides the colour, the standard words and whether a time must be given. */
enum ProductMessageKind: string {

	case PreOrder = 'pre_order';
	case MadeToOrder = 'made_to_order';
	case FromAbroad = 'from_abroad';
	case Restocking = 'restocking';
	case GoodNews = 'good_news';
	case Notice = 'notice';

	/** A customer who reads "Pre-order" must also read when. */
	public function needs_wait(): bool {
		return match ( $this ) {
			self::PreOrder, self::MadeToOrder, self::FromAbroad, self::Restocking => true,
			self::GoodNews, self::Notice => false,
		};
	}
}
