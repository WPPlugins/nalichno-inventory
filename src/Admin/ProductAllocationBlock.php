<?php

declare(strict_types=1);
namespace OctavaWMS\WooCommerceInventory\Admin;

use OctavaWMS\WooCommerceInventory\Permissions;
use OctavaWMS\WooCommerceInventory\Warehouse\ProductAllocation;
use OctavaWMS\WooCommerceInventory\Storage\{Commands,Database,Stock,StorageException};
use Throwable;

/** No nested form: quick allocation never submits or saves the Woo product. */
final class ProductAllocationBlock
{
    public function __construct(private readonly Database $db) {}
    public static function message(string $code):string
    {
        return match($code){
            'allocation_bin_unknown'=>__('Choose a suggested bin or scan its exact code.','nalichno-inventory'),
            'allocation_bin_ambiguous'=>__('This label matches more than one bin. Select a full Room / Bin label.','nalichno-inventory'),
            'allocation_bin_changed','allocation_source_changed','stale_stock'=>__('Stock or the bin changed. Refresh this block before continuing.','nalichno-inventory'),
            'allocation_same_bin'=>__('Choose a destination different from the source bin.','nalichno-inventory'),
            'allocation_use_extended'=>__('Use extended allocation to search this larger warehouse.','nalichno-inventory'),
            'allocation_shortage','transfer_putaway_required'=>__('These units are reserved, held or linked to replenishment. Use the appropriate warehouse workflow.','nalichno-inventory'),
            'product_identity_or_condition_pending','import_review_required'=>__('This item is held for identity, condition or import review.','nalichno-inventory'),
            default=>__('Allocation is unavailable. Review the extended warehouse view.','nalichno-inventory'),
        };
    }
    public function render(int $product,string $notice=''):void
    {
        if(!current_user_can(Permissions::VIEW)||!current_user_can('edit_post',$product))return;
        $data=(new ProductAllocation($this->db,new Commands($this->db)))->snapshot($product);$stock=$data['stock'];
        // Old open tabs cannot interpret source selection: disable their legacy client limit on new markup.
        // Current JS derives limits from the selected source; pending legacy requests still replay unchanged.
        echo '<section class="nalichno-allocation-block" data-product="'.esc_attr((string)$product).'" data-version="'.esc_attr((string)($stock['version']??0)).'" data-actor="'.esc_attr((string)get_current_user_id()).'" data-nonce="'.esc_attr(wp_create_nonce('nalichno_product_allocation_'.$product)).'" data-key="'.esc_attr('nalichno-quick-'.wp_generate_uuid4()).'" data-endpoint="'.esc_url(admin_url('admin-ajax.php')).'" data-limit="0">';
        $uid=wp_unique_id('nalichno-stock-');
        echo '<div class="nalichno-allocation-toolbar"><div class="nalichno-stock-tabs" role="tablist" aria-label="'.esc_attr__('Warehouse stock','nalichno-inventory').'">';
        foreach(['quantities'=>__('Quantities','nalichno-inventory'),'allocation'=>__('Allocation / Move','nalichno-inventory')]as$key=>$label){
            if($key==='allocation'&&!current_user_can(Permissions::MANAGE))continue;
            echo '<button type="button" role="tab" id="'.esc_attr($uid.$key.'-tab').'" aria-controls="'.esc_attr($uid.$key).'" aria-selected="'.($key==='quantities'?'true':'false').'" tabindex="'.($key==='quantities'?'0':'-1').'" data-stock-tab="'.esc_attr($key).'">'.esc_html($label).'</button>';
        }
        echo '</div><a class="nalichno-stock-more" title="'.esc_attr__('Allocate warehouse stock','nalichno-inventory').'" href="'.esc_url(WooScreens::allocationUrl($product)).'">'.esc_html__('More','nalichno-inventory').' <span class="dashicons dashicons-external" aria-hidden="true"></span></a><button type="button" class="button nalichno-allocation-refresh"><span class="dashicons dashicons-update" aria-hidden="true"></span> '.esc_html__('Refresh','nalichno-inventory').'</button></div>';
        if($notice!=='')echo '<p class="nalichno-allocation-result" role="status">'.esc_html($notice).'</p>';
        echo '<div role="tabpanel" tabindex="0" id="'.esc_attr($uid.'quantities').'" aria-labelledby="'.esc_attr($uid.'quantities-tab').'" data-stock-panel="quantities">';
        if(!$stock)echo '<p>'.esc_html__('No local opening stock recorded.','nalichno-inventory').'</p>';
        else{
            $unallocated=0;$inBins=0;$summary=[];
            foreach($stock['positions']as$p){if($p['id']===0)$unallocated=$p['quantity'];else{$inBins+=$p['quantity'];if($p['quantity']>0)$summary[]=($p['room']??'?').' / '.($p['code']??'#'.$p['id']).': '.$p['quantity'].(!$p['pickable']?' · '.__('Archived','nalichno-inventory'):'');}}
            echo '<div class="nalichno-allocation-stats">';
            foreach([__('Physical units','nalichno-inventory')=>$stock['physical'],__('In bins','nalichno-inventory')=>$inBins,__('Unallocated','nalichno-inventory')=>$unallocated]as$label=>$qty)echo '<div class="nalichno-stock-stat"><span>'.esc_html($label).': </span><strong>'.(int)$qty.'</strong></div>';
            echo '</div><h4 class="nalichno-location-heading">'.esc_html__('Current locations','nalichno-inventory').'</h4><div class="nalichno-allocation-bins">';
            if(!$summary)echo '<span class="description">'.esc_html__('No stock in bins yet.','nalichno-inventory').'</span>';
            foreach(array_slice($summary,0,12)as$position)echo '<span class="nalichno-location-badge">'.esc_html($position).'</span>';
            if(count($summary)>12)echo '<span class="description">+'.(count($summary)-12).'</span>';
            echo '</div>';
            echo '<p class="description">'.esc_html__('Reserved','nalichno-inventory').': '.(int)$stock['reserved'].' · '.esc_html__('Unavailable','nalichno-inventory').': '.(int)$stock['held'].'</p>';
            if(!$stock['consistent'])echo '<p>'.esc_html__('Warehouse totals need reconciliation.','nalichno-inventory').'</p>';
        }
        echo '</div>';
        if((int)get_option(\OctavaWMS\WooCommerceInventory\Purchasing\PurchaseSchema::OPTION,0)===1){
            $pending=\OctavaWMS\WooCommerceInventory\Purchasing\PurchaseSchema::pending($this->db,$product);
            // translators: %d: units awaiting allocation.
            if($pending>0)echo '<p class="nalichno-purchase-link">'.esc_html(sprintf(__('Supplier receipt units awaiting linked allocation: %d','nalichno-inventory'),$pending)).' <a href="'.esc_url(PurchaseScreen::url(['purchase_query'=>(string)$product])).'">'.esc_html__('Open deliveries','nalichno-inventory').'</a></p>';
        }
        echo '<p class="nalichno-allocation-feedback" role="status" aria-live="polite"></p>';
        if(current_user_can(Permissions::MANAGE)){
            echo '<div role="tabpanel" tabindex="0" id="'.esc_attr($uid.'allocation').'" aria-labelledby="'.esc_attr($uid.'allocation-tab').'" data-stock-panel="allocation" hidden>';
            if($data['reason']!=='')echo '<p>'.esc_html(self::message($data['reason'])).'</p>';
            elseif($data['bins']===[])echo '<p>'.esc_html__('Create an active bin before allocating stock.','nalichno-inventory').'</p>';
            elseif($stock){
                echo '<span class="nalichno-allocation-options" hidden>'.esc_html(wp_json_encode($data['bins'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)).'</span><div class="nalichno-allocation-fields"><label>'.esc_html__('From','nalichno-inventory').'<select class="nalichno-allocation-source" aria-label="'.esc_attr(__('From','nalichno-inventory')).'">';
                // Allocation is always the default, including when all units are already in bins.
                echo '<option value="0" data-quantity="'.(int)$data['allocatable'].'" selected>'.esc_html__('Unallocated units','nalichno-inventory').' · '.(int)$data['allocatable'].'</option>';
                foreach($data['sources']as$source)if($source['id']>0)echo '<option value="'.(int)$source['id'].'" data-quantity="'.(int)$source['quantity'].'">'.esc_html($source['label'].' · '.$source['quantity']).'</option>';
                echo '</select></label><div class="nalichno-bin-field"><span>'.esc_html__('Scan or select a bin','nalichno-inventory').'</span><input type="text" class="nalichno-bin-input" aria-label="'.esc_attr(__('Scan or select a bin','nalichno-inventory')).'" role="combobox" aria-autocomplete="list" aria-expanded="false" autocomplete="off" maxlength="512"><ul class="nalichno-bin-options" role="listbox" hidden></ul></div><label>'.esc_html__('Quantity','nalichno-inventory').'<input type="number" class="nalichno-allocation-quantity" min="1" step="1" inputmode="numeric"></label></div><p class="description nalichno-source-available" aria-live="polite"></p>';
                if($data['sources']===[])echo '<p>'.esc_html__('No movable units. Picked, held and replenishment-linked units stay protected.','nalichno-inventory').'</p>';
                echo '<p class="description">'.esc_html__('Use the exact bin code or Room / Bin label. Enter selects a bin; it never moves stock.','nalichno-inventory').'</p><button type="button" class="button button-primary nalichno-quick-allocate" disabled>'.esc_html__('Quick allocate','nalichno-inventory').'</button>';
            }
            echo '<p class="nalichno-allocation-links"><a href="'.esc_url(WorkbenchUi::url('locations')).'">'.esc_html__('Manage bins','nalichno-inventory').'</a></p></div>';
        }
        echo '<noscript><p>'.esc_html__('Use extended allocation when JavaScript is unavailable.','nalichno-inventory').'</p></noscript>';
        echo '</section>';
    }
    public function request():array
    {
        if(!Request::isPost())throw new StorageException('allocation_permission_denied');
        $product=Stock::quantity(Request::post('product'));$op=Request::post('operation');
        $write=in_array($op,['allocate','reallocate'],true);
        if(!current_user_can($write?Permissions::MANAGE:Permissions::VIEW)||!current_user_can('edit_post',$product)||!wp_verify_nonce(Request::post('nonce'),'nalichno_product_allocation_'.$product))throw new StorageException('allocation_permission_denied');
        if($write){
            $allocation=new ProductAllocation($this->db,new Commands($this->db));
            $args=[$product,Stock::quantity(Request::post('version'))];
            if($op==='reallocate')$args[]=Stock::quantity(Request::post('from'));
            array_push($args,Stock::quantity(Request::post('bin')),Request::post('text'),Stock::quantity(Request::post('quantity')),Request::post('key'),get_current_user_id());
            if($op==='reallocate')$allocation->reallocate(...$args);else $allocation->allocate(...$args);
        }elseif($op!=='refresh')throw new StorageException('invalid_command');
        ob_start();try{$this->render($product,$write?__('Stock allocated. Physical total is unchanged.','nalichno-inventory'):'');$html=ob_get_contents();}finally{ob_end_clean();}
        return ['html'=>$html,'product'=>$product];
    }
    public function action():void
    {
        try{wp_send_json_success($this->request());}
        catch(Throwable $e){
            $code=$e instanceof StorageException?$e->getMessage():'storage_error';
            $certain=in_array($code,['allocation_permission_denied','allocation_bin_unknown','allocation_bin_ambiguous','allocation_bin_changed','allocation_source_changed','allocation_same_bin','pick_shortage','reservation_shortage','stale_stock','allocation_shortage','allocation_use_extended','product_identity_or_condition_pending','import_review_required','invalid_quantity'],true);
            wp_send_json_error(['message'=>self::message($code),'uncertain'=>!$certain],$code==='allocation_permission_denied'?403:409);
        }
    }
}
