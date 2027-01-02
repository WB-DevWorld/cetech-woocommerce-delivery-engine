<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Returns;

use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ReturnItem;
use CetechDeliveryEngine\Domain\Returns\ReturnMethod;
use CetechDeliveryEngine\Domain\Returns\ReturnOutcome;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;

/** What a customer reads about a return, on the order and in emails. It never promises a later step. */
final class ReturnWording {

	public function __construct( private readonly ReturnChoices $choices = new ReturnChoices() ) {
	}

	public function status( GoodsReturn $return ): string {
		return match ( true ) {
			ReturnStatus::Requested === $return->status => __( 'We are looking at your request', 'cetech-woocommerce-delivery-engine' ),
			$return->was_refused()                      => __( 'Not accepted', 'cetech-woocommerce-delivery-engine' ),
			default                                     => $return->status->label(),
		};
	}

	/** What the status means for the customer now. */
	public function meaning( GoodsReturn $return ): string {
		return match ( $return->status ) {
			ReturnStatus::Requested => __( 'Please keep the goods until we answer.', 'cetech-woocommerce-delivery-engine' ),
			ReturnStatus::Expected  => '' !== $this->choices->customer_sentence( $return ) ? $this->choices->customer_sentence( $return ) : match ( $return->method ) {
				ReturnMethod::CustomerBrings => __( 'Please bring the goods to our shop.', 'cetech-woocommerce-delivery-engine' ),
				ReturnMethod::ShopCollects   => __( 'We will collect the goods from you.', 'cetech-woocommerce-delivery-engine' ),
				ReturnMethod::CustomerSends  => __( 'Please send the goods to us.', 'cetech-woocommerce-delivery-engine' ),
				ReturnMethod::Undelivered    => __( 'The goods are coming back to our shop.', 'cetech-woocommerce-delivery-engine' ),
			},
			ReturnStatus::OnTheWay  => __( 'The goods are on their way back to our shop.', 'cetech-woocommerce-delivery-engine' ),
			ReturnStatus::Received  => __( 'We have the goods and are checking them.', 'cetech-woocommerce-delivery-engine' ),
			ReturnStatus::Cancelled => '',
			ReturnStatus::Completed => match ( $return->outcome ) {
				ReturnOutcome::Refunded  => __( 'We made a refund for this return. How soon you see the money depends on how you paid.', 'cetech-woocommerce-delivery-engine' ),
				ReturnOutcome::Replaced  => __( 'We replaced the goods.', 'cetech-woocommerce-delivery-engine' ),
				ReturnOutcome::Repaired  => __( 'We repaired the goods.', 'cetech-woocommerce-delivery-engine' ),
				ReturnOutcome::SentAgain => __( 'We delivered the goods again.', 'cetech-woocommerce-delivery-engine' ),
				ReturnOutcome::GivenBack => __( 'We gave the goods back to you.', 'cetech-woocommerce-delivery-engine' ),
				default                  => __( 'Contact us if you have a question about it.', 'cetech-woocommerce-delivery-engine' ),
			},
		};
	}

	/** Who pays for the way back, once that is agreed. */
	public function cost( GoodsReturn $return ): string {
		return match ( true ) {
			$return->reason->is_undelivered(), in_array( $return->status, [ ReturnStatus::Requested, ReturnStatus::Cancelled ], true ) => '',
			ReturnPayer::Shop === $return->payer     => __( 'We pay for it.', 'cetech-woocommerce-delivery-engine' ),
			ReturnPayer::Customer === $return->payer => __( 'You pay for it.', 'cetech-woocommerce-delivery-engine' ),
			default                                  => '',
		};
	}

	public static function goods( GoodsReturn $return ): string {
		return implode( ', ', array_map( static fn ( ReturnItem $item ): string => $item->name . ' × ' . $item->quantity, $return->items ) );
	}
}
