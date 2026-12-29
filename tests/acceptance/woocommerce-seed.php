<?php
/**
 * Fills the test store. Run with "wp eval-file".
 *
 * @package SoftPro\Stagetrace
 */

$category = wp_insert_term( 'Licences', 'product_cat' )['term_id'];
for ( $i = 1; $i <= 5; $i++ ) {
	$product = new WC_Product_Simple();
	$product->set_name( "Product $i" );
	$product->set_regular_price( '10' );
	$product->set_category_ids( array( $category ) );
	$product->save();
}
foreach ( array( 'Orders', 'Stock' ) as $name ) {
	$webhook = new WC_Webhook();
	$webhook->set_name( $name );
	$webhook->set_status( 'active' );
	$webhook->set_topic( 'order.created' );
	$webhook->set_delivery_url( 'https://erp.test/' . strtolower( $name ) );
	$webhook->set_user_id( 1 );
	$webhook->save();
}
