<?php
if (!defined('ABSPATH')) {
	exit;
}

/**
 * Pedidos → ERP. Al pasar un pedido a uno de los estados elegidos se encola el envío con Action Scheduler
 * (incluido en WooCommerce): el checkout no espera al ERP y, si el ERP no responde 2xx, se reintenta
 * (1, 5, 15, 60 y 180 minutos). El ERP descarta duplicados por `wc_order_id`, así que reenviar es seguro; si
 * el pedido había llegado sin pagar y ya se pagó, el ERP confirma (o factura) la venta que estaba en borrador.
 *
 * Un pedido ya enviado que se cancela, falla o se reembolsa se vuelve a mandar con su estado completo (incluidas las
 * unidades repuestas, el envío reembolsado y quién devolvió el dinero): el ERP anula la venta o registra la devolución de lo que falte, y así repone su stock.
 */
final class Nimbus_ERP_Orders {
	const ACTION = 'nimbus_erp_send_order';
	const SENT_META = '_nimbus_erp_sent';
	/** Marca de «ya enviado» de las versiones con el nombre Codegea ERP (antes de 1.2.0). */
	const LEGACY_SENT_META = '_codegea_erp_sent';
	/** Estado con el que se envió el pedido (para volver a avisar cuando un pedido sin pagar se paga). */
	const SENT_STATUS_META = '_nimbus_erp_sent_status';
	const PAID_STATUSES = array('processing', 'completed');
	/** Estados que cierran el pedido: el ERP repone el stock de la venta. */
	const CLOSED_STATUSES = array('cancelled', 'failed', 'refunded');
	/** Marca del reembolso que repuso productos («Reponer artículos reembolsados»). */
	const RESTOCKED_META = '_nimbus_erp_restocked';
	const RETRY_MINUTES = array(1, 5, 15, 60, 180);

	public static function init() {
		add_action('woocommerce_order_status_changed', array(__CLASS__, 'on_status_changed'), 10, 3);
		add_action('woocommerce_refund_created', array(__CLASS__, 'on_refund_created'), 10, 2);
		add_action(self::ACTION, array(__CLASS__, 'send'), 10, 2);
		add_filter('woocommerce_order_actions', array(__CLASS__, 'order_actions'));
		add_action('woocommerce_order_action_nimbus_erp_resend', array(__CLASS__, 'resend'));
	}

	public static function on_status_changed($order_id, $from, $to) {
		$order = wc_get_order($order_id);
		if ($order && in_array($to, self::CLOSED_STATUSES, true)) {
			if (self::was_sent($order)) {
				self::enqueue($order_id, 0, 0);
			}
			return;
		}
		if (!in_array($to, (array) Nimbus_ERP_Settings::get('order_statuses'), true)) {
			return;
		}
		// Un pedido que ya llegó al ERP no se reenvía solo por cambiar de estado (ej. procesando → completado).
		if (!$order) {
			return;
		}
		// Ya enviado: solo se vuelve a avisar si llegó sin pagar (ej. «En espera») y ahora se pagó, para que el
		// ERP confirme la venta que quedó en borrador. Procesando → Completado no se reenvía.
		if (self::was_sent($order)) {
			$was_paid = in_array((string) $order->get_meta(self::SENT_STATUS_META), self::PAID_STATUSES, true);
			if ($was_paid || !in_array($to, self::PAID_STATUSES, true)) {
				return;
			}
		}
		self::enqueue($order_id, 0, 0);
	}

	private static function was_sent(WC_Order $order) {
		return $order->get_meta(self::SENT_META) || $order->get_meta(self::LEGACY_SENT_META);
	}

	/** Reembolso (parcial o total) de un pedido ya enviado: el ERP registra la devolución de lo repuesto. */
	public static function on_refund_created($refund_id, $args) {
		$refund = wc_get_order($refund_id);
		if (!$refund instanceof WC_Order_Refund) {
			return;
		}
		if (!empty($args['restock_items'])) {
			$refund->update_meta_data(self::RESTOCKED_META, 'yes');
			$refund->save();
		}
		$order = wc_get_order($refund->get_parent_id());
		if ($order && self::was_sent($order)) {
			self::enqueue($order->get_id(), 0, 0);
		}
	}

	public static function order_actions($actions) {
		$actions['nimbus_erp_resend'] = __('Enviar al ERP', 'nimbus-erp-for-woocommerce');
		return $actions;
	}

	public static function resend($order) {
		self::send($order->get_id(), count(self::RETRY_MINUTES));
	}

	private static function enqueue($order_id, $attempt, $delay_minutes) {
		$args = array('order_id' => (int) $order_id, 'attempt' => (int) $attempt);
		if (function_exists('as_schedule_single_action')) {
			// Un reembolso total avisa dos veces (reembolso y cambio de estado): basta un envío. Solo cuenta uno que
			// todavía no empezó (entero); el que ya corre pudo leer el pedido antes de este cambio.
			if (is_int(as_next_scheduled_action(self::ACTION, $args, 'nimbus-erp-for-woocommerce'))) {
				return;
			}
			as_schedule_single_action(time() + $delay_minutes * MINUTE_IN_SECONDS, self::ACTION, $args, 'nimbus-erp-for-woocommerce');
		} else {
			self::send($args['order_id'], $args['attempt']);
		}
	}

	public static function send($order_id, $attempt = 0) {
		$order = wc_get_order($order_id);
		if (!$order || !Nimbus_ERP_Settings::is_configured()) {
			return;
		}
		$result = Nimbus_ERP_Client::post('orders', self::payload($order));
		if ($result['ok']) {
			$body = is_array($result['body']) ? $result['body'] : array();
			$erp_order = $body['orderId'] ?? null;
			$action = (string) ($body['action'] ?? '');
			if ($action === 'ignored') {
				Nimbus_ERP_Log::add('pedido', '#' . $order_id, true, (string) ($body['message'] ?? ''));
				return;
			}
			$order->update_meta_data(self::SENT_META, current_time('mysql'));
			$order->update_meta_data(self::SENT_STATUS_META, $order->get_status());
			$order->save();
			$message = (string) ($body['message'] ?? '');
			if ($action === '' && in_array($order->get_status(), self::CLOSED_STATUSES, true)) {
				$action = 'review';
				$message = 'El ERP no anuló la venta de este pedido: actualiza el ERP y usa la acción «Enviar al ERP», o anúlala a mano.';
			}
			if ($message !== '') {
				$order->add_order_note($message);
				Nimbus_ERP_Log::add('pedido', '#' . $order_id, $action !== 'review', $message);
				return;
			}
			if ($erp_order) {
				$order->add_order_note(sprintf('Pedido enviado al ERP (orden #%d).', $erp_order));
				Nimbus_ERP_Log::add('pedido', '#' . $order_id, true, 'Orden #' . $erp_order);
				return;
			}
			// El ERP respondió bien, pero sin orden: no reconoció ningún SKU del pedido.
			$problem = 'El ERP recibió el pedido pero no creó la venta: ninguno de sus productos tiene un SKU que exista en el ERP. Corrige los SKU y usa la acción «Enviar al ERP» del pedido.';
			$order->add_order_note($problem);
			Nimbus_ERP_Log::add('pedido', '#' . $order_id, false, $problem);
			return;
		}
		Nimbus_ERP_Log::add('pedido', '#' . $order_id, false, $result['error']);
		if ($attempt < count(self::RETRY_MINUTES) && Nimbus_ERP_Client::is_retryable($result)) {
			self::enqueue($order_id, $attempt + 1, self::RETRY_MINUTES[$attempt]);
			return;
		}
		$order->add_order_note('No se pudo enviar el pedido al ERP: ' . $result['error']);
	}

	/** Unidades repuestas por los reembolsos de cada línea del pedido: id de la línea → cantidad. */
	private static function restocked(WC_Order $order) {
		$restocked = array();
		foreach ($order->get_refunds() as $refund) {
			if ($refund->get_meta(self::RESTOCKED_META) !== 'yes') {
				continue;
			}
			foreach ($refund->get_items() as $item) {
				$id = (int) $item->get_meta('_refunded_item_id');
				$restocked[$id] = ($restocked[$id] ?? 0) + abs((float) $item->get_quantity());
			}
		}
		return $restocked;
	}

	/** Envío reembolsado hasta ahora, sin impuestos. */
	private static function refunded_shipping(WC_Order $order) {
		$total = 0.0;
		foreach ($order->get_refunds() as $refund) {
			foreach ($refund->get_items('shipping') as $item) {
				/** @var WC_Order_Item_Shipping $item */
				$total += abs((float) $item->get_total());
			}
		}
		return round($total, 4);
	}

	/**
	 * Reembolsos del pedido, del más viejo al más nuevo. `gateway`: el dinero lo devolvió la pasarela (botón
	 * «Reembolsar con…»); si no, es un reembolso manual y la tienda tiene que devolverlo por su cuenta.
	 */
	private static function refunds(WC_Order $order) {
		$refunds = array();
		foreach ($order->get_refunds() as $refund) {
			$date = $refund->get_date_created();
			$refunds[] = array(
				'id' => (int) $refund->get_id(),
				'amount' => round((float) $refund->get_amount(), 2),
				'date' => $date ? $date->format('c') : null,
				'gateway' => (bool) $refund->get_refunded_payment(),
			);
		}
		usort($refunds, function ($a, $b) {
			return $a['id'] <=> $b['id'];
		});
		return $refunds;
	}

	/** Cargos del pedido fuera de sus productos, sin impuestos: recargos y, en negativo, descuentos. */
	private static function fees(WC_Order $order) {
		$fees = array();
		foreach ($order->get_items('fee') as $item) {
			/** @var WC_Order_Item_Fee $item */
			$fees[] = array(
				'name' => $item->get_name(),
				'total' => round((float) $item->get_total(), 4),
				'tax' => round((float) $item->get_total_tax(), 4),
			);
		}
		return $fees;
	}

	/** Cupones del pedido con lo que descontó cada uno (con impuestos): el ERP registra su uso en Fidelidad. */
	private static function coupons(WC_Order $order) {
		$coupons = array();
		foreach ($order->get_items('coupon') as $item) {
			/** @var WC_Order_Item_Coupon $item */
			$coupons[] = array(
				'code' => strtoupper((string) $item->get_code()),
				'discount' => round((float) $item->get_discount() + (float) $item->get_discount_tax(), 2),
			);
		}
		return $coupons;
	}

	/**
	 * Dirección de envío para despachar el pedido desde el ERP; sin dirección de envío, la de facturación.
	 * La provincia va con su nombre (no el código de WooCommerce).
	 */
	private static function shipping_address(WC_Order $order) {
		$use_shipping = $order->get_shipping_address_1() !== '';
		$get = function ($field) use ($order, $use_shipping) {
			$method = ($use_shipping ? 'get_shipping_' : 'get_billing_') . $field;
			return method_exists($order, $method) ? (string) $order->$method() : '';
		};
		$country = $get('country');
		$state = $get('state');
		$states = $country !== '' ? WC()->countries->get_states($country) : array();
		$phone = $get('phone');
		return array(
			'name' => trim($get('first_name') . ' ' . $get('last_name')),
			'company' => $get('company'),
			'address_1' => $get('address_1'),
			'address_2' => $get('address_2'),
			'city' => $get('city'),
			'state' => is_array($states) && isset($states[$state]) ? html_entity_decode($states[$state]) : $state,
			'postcode' => $get('postcode'),
			'country' => $country,
			'phone' => $phone !== '' ? $phone : $order->get_billing_phone(),
		);
	}

	/** Primer método de envío del pedido (`local_pickup` / `pickup_location` = retiro en tienda). */
	private static function shipping_method(WC_Order $order) {
		foreach ($order->get_shipping_methods() as $item) {
			/** @var WC_Order_Item_Shipping $item */
			return array('id' => (string) $item->get_method_id(), 'title' => (string) $item->get_method_title());
		}
		return null;
	}

	/**
	 * Formato que espera el ERP (`POST /api/plugins/wordpress/webhook/orders`). Montos sin impuestos y la tasa
	 * que cobró la tienda por línea, para que la venta del ERP sume lo mismo que pagó el cliente.
	 */
	public static function payload(WC_Order $order) {
		$items = array();
		$restocked = self::restocked($order);
		foreach ($order->get_items() as $item_id => $item) {
			/** @var WC_Order_Item_Product $item */
			$product = $item->get_product();
			$qty = max(1, (int) $item->get_quantity());
			$subtotal = (float) $item->get_subtotal();
			$total = (float) $item->get_total();
			$tax = (float) $item->get_total_tax();
			$items[] = array(
				'sku' => $product ? $product->get_sku() : '',
				'quantity' => $qty,
				'unit_price' => round($subtotal / $qty, 4),
				'discount_pct' => $subtotal > 0 ? round(($subtotal - $total) / $subtotal * 100, 4) : 0,
				'tax_rate' => $total > 0 ? round($tax / $total * 100, 4) : 0,
				'name' => $item->get_name(),
				'restocked' => $restocked[$item_id] ?? 0,
			);
		}

		$name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
		$ruc = (string) $order->get_meta('_billing_cedula_ruc');
		if ($ruc === '') {
			// La que pide en el checkout el plugin «Nimbus Facturación», si está en la misma tienda.
			$ruc = (string) $order->get_meta('_nimbus_fac_identificacion');
		}
		/** Para tiendas que guardan la cédula/RUC en otro campo del checkout. */
		$ruc = (string) apply_filters('nimbus_erp_client_ruc', $ruc, $order);

		$payload = array(
			'wc_order_id' => (int) $order->get_id(),
			'status' => $order->get_status(),
			'order_mode' => (string) Nimbus_ERP_Settings::get('order_mode'),
			'payment_method' => $order->get_payment_method(),
			'currency' => $order->get_currency(),
			'client' => array(
				'name' => $name !== '' ? $name : $order->get_billing_company(),
				'email' => $order->get_billing_email(),
				'phone' => $order->get_billing_phone(),
				'ruc' => $ruc !== '' ? $ruc : null,
			),
			'items' => $items,
			'shipping' => (float) $order->get_shipping_total(),
			'shipping_tax' => (float) $order->get_shipping_tax(),
			'fees' => self::fees($order),
			'total' => (float) $order->get_total(),
			'refunded_total' => (float) $order->get_total_refunded(),
			'refunded_shipping' => self::refunded_shipping($order),
			'refunds' => self::refunds($order),
			'notes' => $order->get_customer_note(),
			'coupons' => self::coupons($order),
			'shipping_address' => self::shipping_address($order),
		);
		$method = self::shipping_method($order);
		if ($method) {
			$payload['shipping_method'] = $method;
		}
		$warehouse = (int) Nimbus_ERP_Settings::get('warehouse_id');
		if ($warehouse > 0) {
			$payload['warehouse_id'] = $warehouse;
		}
		return apply_filters('nimbus_erp_order_payload', $payload, $order);
	}
}
