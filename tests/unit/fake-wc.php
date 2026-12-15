<?php
/**
 * Minimal fake WooCommerce product for the fake-WP unit suites (no network, no DB).
 *
 * Post fields hold name/status/description/short description; prices and stock
 * live in post meta like WooCommerce. A product's type comes from the meta key
 * _fake_type (default simple). $GLOBALS['wc_save_tamper'] may alter a product
 * just before save to simulate a store that does not keep what was written.
 */
class WC_Product {
	public $id = 0;
	public $data = array();
	public function get_id() { return $this->id; }
	private function m( $k, $d = '' ) { $v = get_post_meta( $this->id, $k, true ); return '' === $v ? $d : $v; }
	public function load( $id ) {
		$p          = get_post( $id );
		$this->id   = $p->ID;
		$this->data = array(
			'name'              => $p->post_title,
			'status'            => $p->post_status,
			'description'       => $p->post_content,
			'short_description' => $p->post_excerpt,
			'regular_price'     => (string) $this->m( '_regular_price' ),
			'sale_price'        => (string) $this->m( '_sale_price' ),
			'manage_stock'      => 'yes' === $this->m( '_manage_stock', 'no' ),
			'stock_quantity'    => '' === $this->m( '_stock' ) ? null : (int) $this->m( '_stock' ),
			'stock_status'      => (string) $this->m( '_stock_status', 'instock' ),
			'type'              => (string) $this->m( '_fake_type', 'simple' ),
		);
		return $this;
	}
	public function get_type() { return $this->data['type']; }
	public function is_type( $t ) { return in_array( $this->data['type'], (array) $t, true ); }
	public function get_name( $c = 'view' ) { return $this->data['name']; }
	public function get_status( $c = 'view' ) { return $this->data['status']; }
	public function get_description( $c = 'view' ) { return $this->data['description']; }
	public function get_short_description( $c = 'view' ) { return $this->data['short_description']; }
	public function get_regular_price( $c = 'view' ) { return $this->data['regular_price']; }
	public function get_sale_price( $c = 'view' ) { return $this->data['sale_price']; }
	public function get_price( $c = 'view' ) { return '' !== $this->data['sale_price'] ? $this->data['sale_price'] : $this->data['regular_price']; }
	public function get_manage_stock( $c = 'view' ) { return $this->data['manage_stock']; }
	public function get_stock_quantity( $c = 'view' ) { return $this->data['stock_quantity']; }
	public function get_stock_status( $c = 'view' ) { return $this->data['stock_status']; }
	public function get_sku( $c = 'view' ) { return ''; }
	public function get_featured( $c = 'view' ) { return false; }
	public function get_image_id( $c = 'view' ) { return 0; }
	public function get_gallery_image_ids( $c = 'view' ) { return array(); }
	public function get_category_ids( $c = 'view' ) { return array(); }
	public function get_attributes( $c = 'view' ) { return array(); }
	public function get_children() { return array(); }
	public function set_name( $v ) { $this->data['name'] = $v; }
	public function set_status( $v ) { $this->data['status'] = $v; }
	public function set_description( $v ) { $this->data['description'] = $v; }
	public function set_short_description( $v ) { $this->data['short_description'] = $v; }
	public function set_regular_price( $v ) { $this->data['regular_price'] = (string) $v; }
	public function set_sale_price( $v ) { $this->data['sale_price'] = (string) $v; }
	public function set_manage_stock( $v ) { $this->data['manage_stock'] = (bool) $v; }
	public function set_stock_quantity( $v ) { $this->data['stock_quantity'] = '' === $v || null === $v ? null : (int) $v; }
	public function set_stock_status( $v ) { $this->data['stock_status'] = (string) $v; }
	public function save() {
		if ( ! empty( $GLOBALS['wc_save_tamper'] ) ) {
			call_user_func( $GLOBALS['wc_save_tamper'], $this );
		}
		$d = $this->data;
		wp_update_post( array( 'ID' => $this->id, 'post_title' => $d['name'], 'post_status' => $d['status'], 'post_content' => $d['description'], 'post_excerpt' => $d['short_description'] ) );
		$meta = array( '_regular_price' => $d['regular_price'], '_sale_price' => $d['sale_price'], '_manage_stock' => $d['manage_stock'] ? 'yes' : 'no', '_stock' => null === $d['stock_quantity'] ? '' : (string) $d['stock_quantity'], '_stock_status' => $d['stock_status'] );
		foreach ( $meta as $k => $v ) {
			$GLOBALS['meta'][ $this->id ][ $k ] = array( $v );
		}
		$GLOBALS['wc_saves'][] = $this->id;
		return $this->id;
	}
}
class WC_Product_Simple extends WC_Product {}
function wc_get_product( $id ) {
	$p = get_post( $id );
	if ( ! $p || 'product' !== $p->post_type ) {
		return false;
	}
	$w = new WC_Product_Simple();
	return $w->load( $p->ID );
}
