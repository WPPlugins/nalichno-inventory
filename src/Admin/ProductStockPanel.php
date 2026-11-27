<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Admin;

use OctavaWMS\WooCommerceInventory\{Catalogue, Permissions};
use OctavaWMS\WooCommerceInventory\External\{ExternalSchema, ExternalStock};
use OctavaWMS\WooCommerceInventory\Storage\{Commands, Database};
use OctavaWMS\WooCommerceInventory\Warehouse\Availability;
use OctavaWMS\WooCommerceInventory\Workflow\Projection;
use Throwable;

/** Native Woo product/variation editing. Displays stock; product Save never posts quantities. */
final class ProductStockPanel
{
    public function __construct(private readonly Database $db)
    {
    }

    public function register(): void
    {
        add_action('woocommerce_product_options_inventory_product_data',[$this,'inventory']);
        add_action('woocommerce_product_after_variable_attributes',[$this,'variation'],20,3);
        add_action('admin_enqueue_scripts',[$this,'assets']);
    }

    public function inventory(): void
    {
        global $product_object,$post;
        $p=$product_object instanceof \WC_Product?$product_object:wc_get_product((int)($post->ID??0));
        if($p)$this->render($p,true);
    }

    public function variation(int $loop,array $data,object $variation):void
    {
        $p=wc_get_product((int)$variation->ID);if($p)$this->render($p,false);
    }

    public function render(\WC_Product $p,bool $local=true): void
    {
        if(!current_user_can(Permissions::VIEW)||!current_user_can('edit_post',$p->get_id()))return;
        echo '<section class="nalichno-product-stock"><h3>'.esc_html__('Nalichno stock sources','nalichno-inventory').'</h3>';
        if($p->is_type('variable')){echo '<p>'.esc_html__('Open each exact variation to see its local and external quantities. The parent has no pooled warehouse balance.','nalichno-inventory').'</p></section>';return;}
        try{
            $projection=new Projection($this->db);$enabled=$projection->enabled($p->get_id());$stock=(new Availability($this->db))->product($p->get_id());
            echo '<p><strong>'.esc_html__('Online stock source','nalichno-inventory').':</strong> '.esc_html($enabled?__('Nalichno enrolled','nalichno-inventory'):__('Native WooCommerce stock','nalichno-inventory')).'</p>';
            if($enabled)echo '<p class="nalichno-enrolled-control" data-nalichno-enrolled="1">'.esc_html__('Local stock is managed by Nalichno. Use receiving or allocation; saving this product does not change its warehouse balance.','nalichno-inventory').'</p>';
            if($stock){
                $values=$local?[__('Physical units','nalichno-inventory')=>$stock['physical'],__('Reserved','nalichno-inventory')=>$stock['reserved'],__('Unavailable','nalichno-inventory')=>$stock['held'],__('Local sellable','nalichno-inventory')=>$projection->quantity($p->get_id())]:[__('Local sellable','nalichno-inventory')=>$projection->quantity($p->get_id())];
                echo '<dl class="nalichno-product-quantities">';foreach($values as$label=>$value)echo '<div><dt>'.esc_html($label).'</dt><dd>'.(int)$value.'</dd></div>';echo '</dl>';
                if($local){echo '<ul>';foreach($stock['positions']as$position)if($position['quantity']>0)echo '<li>'.esc_html($position['id']===0?__('Unallocated','nalichno-inventory'):($position['room']??'?').' / '.($position['code']??'?')).': <strong>'.(int)$position['quantity'].'</strong></li>';echo '</ul>';}
            }else{echo '<p>'.esc_html__('No local opening stock recorded.','nalichno-inventory').'</p>';}
            if(current_user_can(Permissions::MANAGE))echo '<p><a class="button" href="'.esc_url(WooScreens::allocationUrl($p->get_id())).'">'.esc_html__('Open local receiving and allocation','nalichno-inventory').'</a></p>';
            $this->external($p);
        }catch(Throwable $e){echo '<p>'.esc_html__('Warehouse information is unavailable.','nalichno-inventory').'</p>';}
        echo '</section>';
    }

    private function external(\WC_Product $p):void
    {
        echo '<h4>'.esc_html__('External warehouses','nalichno-inventory').'</h4><p>'.esc_html__('External quantities are separate from local physical stock, reservations and immediate checkout. Customers see availability and lead time only.','nalichno-inventory').'</p>';
        if(!ExternalSchema::configured()){echo '<p>'.esc_html__('External warehouse storage needs setup. Local warehouse operations remain available.','nalichno-inventory').'</p>';}
        else{
            try{$items=(new ExternalStock($this->db,new Commands($this->db)))->items($p->get_id());
                if(!$items)echo '<p>'.esc_html__('No verified external quantity recorded for this item.','nalichno-inventory').'</p>';
                // translators: 1: minimum working days; 2: maximum working days.
                foreach($items as$r){echo '<div class="nalichno-external-item"><strong>'.esc_html($r['name'].' · '.$r['code']).'</strong><span>'.esc_html__('External quantity','nalichno-inventory').': '.(int)$r['quantity'].'</span><span>'.esc_html(sprintf(__('%1$d–%2$d working days','nalichno-inventory'),$r['lead_min'],$r['lead_max'])).'</span><small>'.esc_html(!hash_equals($r['identity'],\OctavaWMS\WooCommerceInventory\Import\Imports::identity($p))?__('Identity review required; not published','nalichno-inventory'):(!(int)$r['active']?__('Archived','nalichno-inventory'):((int)$r['public_enabled']?__('Website availability enabled','nalichno-inventory'):__('Not published','nalichno-inventory')))).'</small>';
                    if(current_user_can(Permissions::MANAGE))echo '<a href="'.esc_url(ExternalScreen::url(['warehouse'=>$r['warehouse_id'],'product_id'=>$p->get_id()])).'">'.esc_html__('Receive external quantity','nalichno-inventory').'</a>';echo '</div>';}
            }catch(Throwable $e){echo '<p>'.esc_html__('External warehouse information needs review.','nalichno-inventory').'</p>';}
        }
        if(current_user_can(Permissions::MANAGE))echo '<p><a class="button" href="'.esc_url(ExternalScreen::url()).'">'.esc_html__('Manage External warehouses','nalichno-inventory').'</a></p>';
        if(current_user_can(Permissions::MANAGE))echo '<p><a class="button" href="'.esc_url(ReplenishmentScreen::url(['draft_product'=>$p->get_id()])).'">'.esc_html__('Plan replenishment','nalichno-inventory').'</a></p>';
        $legacy=$p->get_meta('_ironlogic_second_warehouse_quantity');
        if(is_scalar($legacy)&&(string)$legacy!=='')echo '<p class="nalichno-legacy-stock">'.esc_html__('Legacy external quantity (unverified; not imported):','nalichno-inventory').' '.esc_html((function_exists('mb_substr')?mb_substr((string)$legacy,0,160,'UTF-8'):substr((string)$legacy,0,160))).'</p>';
    }

    public function assets(string $hook):void
    {
        if(in_array($hook,['post.php','post-new.php'],true)&&get_current_screen()?->post_type==='product'&&current_user_can(Permissions::VIEW)){
            wp_enqueue_style('nalichno-product-stock',plugins_url('product-stock.css',__FILE__),[],substr(hash_file('sha256',__DIR__.'/product-stock.css'),0,12));
            wp_enqueue_script('nalichno-product-stock',plugins_url('product-stock.js',__FILE__),['jquery'],substr(hash_file('sha256',__DIR__.'/product-stock.js'),0,12),true);
        }
    }
}
