<?php
if (!defined('ABSPATH')) {
	exit;
}
// Vista incluida desde Nimbus_ERP_Admin::render(): sus variables son locales de ese método, no globales.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$s = Nimbus_ERP_Settings::all();
$info = Nimbus_ERP_Settings::erp_info();
$warehouses = Nimbus_ERP_Settings::warehouses();
$erp_default = null;
foreach ($warehouses as $w) {
	if ((int) $w['id'] === (int) ($info['stock_warehouse_id'] ?? 0)) {
		$erp_default = $w;
	}
}
?>
<?php if (!Nimbus_ERP_Settings::is_connected()) : ?>
	<div class="notice notice-warning inline cerp-notice">
		<p>Para elegir la bodega, primero <a href="<?php echo esc_url(Nimbus_ERP_Admin::url('conexion')); ?>">conecta la tienda con el ERP</a>: las bodegas se listan desde allá.</p>
	</div>
<?php endif; ?>

<div class="cerp-settings">
<?php Nimbus_ERP_Admin::form_open('stock'); ?>
<section class="cerp-card">
	<h2>Bodega de la tienda</h2>
	<p class="cerp-muted">Los pedidos de la tienda descuentan el stock de esta bodega del ERP.</p>
	<div>
	<?php if ($warehouses) : ?>
		<div class="cerp-options">
			<label class="cerp-option">
				<input type="radio" name="warehouse_id" value="0" <?php checked((int) $s['warehouse_id'], 0); ?>>
				<span><strong>La que elija el ERP</strong>
					<small><?php echo $erp_default ? esc_html('Hoy: ' . $erp_default['name']) : 'Hoy: la bodega por defecto de Ventas.'; ?></small></span>
			</label>
			<?php foreach ($warehouses as $w) : ?>
				<label class="cerp-option">
					<input type="radio" name="warehouse_id" value="<?php echo (int) $w['id']; ?>" <?php checked((int) $s['warehouse_id'], (int) $w['id']); ?>>
					<span>
						<strong><?php echo esc_html($w['name']); ?><?php if (!empty($w['is_main'])) : ?> <em class="cerp-tag">Principal</em><?php endif; ?></strong>
						<small>Código <?php echo esc_html($w['code']); ?> · ID <?php echo (int) $w['id']; ?></small>
					</span>
				</label>
			<?php endforeach; ?>
		</div>
		<p class="cerp-muted cerp-footnote">Lista traída del ERP <?php echo esc_html(Nimbus_ERP_Admin::ago($info['checked_at'] ?? '')); ?>. ¿Creaste una bodega nueva? Usa «Actualizar lista».</p>
	<?php elseif (Nimbus_ERP_Settings::is_connected()) : ?>
		<div class="notice notice-info inline cerp-notice"><p>El ERP todavía no tiene bodegas. Créalas en el ERP (Inventario → Bodegas) y actualiza la lista.</p></div>
	<?php endif; ?>
	<?php if (Nimbus_ERP_Settings::is_configured()) : ?>
		<p class="cerp-actions cerp-refresh"><button type="submit" name="refresh" value="1" class="button cerp-btn-icon"><span class="dashicons dashicons-update" aria-hidden="true"></span>Actualizar lista</button></p>
	<?php endif; ?>
	</div>
</section>

<section class="cerp-card">
	<h2>Cambios de stock hechos en la tienda</h2>
	<label class="cerp-check">
		<input type="checkbox" name="stock_to_erp" value="1" <?php checked($s['stock_to_erp'], 'yes'); ?>>
		<span><strong>Pasar al ERP los cambios de stock hechos a mano en WooCommerce</strong>
			<small>Útil mientras el inventario se siga llevando en la tienda. Se pasa cuánto cambió (+3, −2), no el valor: una venta del ERP que la tienda todavía no recibió no se pisa. Los descuentos por pedidos no se pasan: el ERP ya los descuenta al recibir el pedido.</small></span>
	</label>
</section>
<p class="cerp-save"><button type="submit" class="button button-primary">Guardar</button></p>
</form>
</div>
