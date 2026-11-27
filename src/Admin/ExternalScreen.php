<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Admin;

use OctavaWMS\WooCommerceInventory\{Catalogue, Permissions};
use OctavaWMS\WooCommerceInventory\External\{ExternalSchema, ExternalStock};
use OctavaWMS\WooCommerceInventory\Import\Imports;
use OctavaWMS\WooCommerceInventory\Storage\{Commands, Database, StorageException};
use Throwable;

final class ExternalScreen
{
    public function __construct(private readonly Database $db)
    {
    }

    public static function url(array $args = []): string
    {
        return WorkbenchUi::url('external',$args);
    }

    public static function message(string $code): string
    {
        return match($code){
            'saved'=>__('External warehouse saved. Local warehouse stock is unchanged.','nalichno-inventory'),
            'received'=>__('External quantity recorded. This does not add local or checkout stock.','nalichno-inventory'),
            'setup'=>__('External warehouse storage is ready. No quantities were posted.','nalichno-inventory'),
            'stale_external_stock','stale_external_warehouse'=>__('This external record changed. Reload and review before retrying.','nalichno-inventory'),
            'external_code_exists'=>__('This external warehouse code already exists.','nalichno-inventory'),
            'external_warehouse_inactive'=>__('Restore the external warehouse before receiving stock.','nalichno-inventory'),
            'import_review_required','product_identity_or_condition_pending'=>__('This product is held for identity, condition or import review. No external stock was posted.','nalichno-inventory'),
            'external_identity_review_required'=>__('Confirm a verified external count for the changed item before receiving more stock.','nalichno-inventory'),
            'catalogue_changed'=>__('The exact product changed. Review its identity before recording external stock.','nalichno-inventory'),
            default=>__('The external operation could not be completed. Review the fields and reload; local stock was not changed.','nalichno-inventory'),
        };
    }

    private function start(string $operation,array $fields=[]): void
    {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="nalichno-external-form"><input type="hidden" name="action" value="nalichno_external"><input type="hidden" name="operation" value="'.esc_attr($operation).'"><input type="hidden" name="key" value="'.esc_attr('nalichno-external-'.wp_generate_uuid4()).'">';
        wp_nonce_field('nalichno_external');
        foreach($fields as$k=>$v)echo '<input type="hidden" name="'.esc_attr($k).'" value="'.esc_attr((string)$v).'">';
    }

    private function field(string $name, string $label, string $type = 'text', string $value = '', array $bounds = []): void
    {
        echo '<p><label>' . esc_html($label) . ' <input name="' . esc_attr($name) . '" type="' . esc_attr($type) . '" value="' . esc_attr($value) . '" required';
        foreach (['maxlength', 'min', 'max', 'step'] as $attribute) {
            if (isset($bounds[$attribute])) {
                echo ' ' . esc_attr($attribute) . '="' . esc_attr((string) $bounds[$attribute]) . '"';
            }
        }
        echo '></label></p>';
    }

    public function render(): void
    {
        if(!current_user_can(Permissions::VIEW))return;
        echo '<div class="nalichno-workbench"><header class="nalichno-work-heading"><div><h3>'.esc_html__('External warehouses','nalichno-inventory').'</h3><p>'.esc_html__('Quantity-based stock per exact item, without bins. External availability has a lead time and stays separate from local picking and immediate checkout stock.','nalichno-inventory').'</p></div></header>';
        if(($notice = WorkbenchUi::value('external_notice')) !== '')echo '<div class="notice notice-info"><p>'.esc_html(self::message(sanitize_key($notice))).'</p></div>';
        try{
            if(!ExternalSchema::configured())throw new StorageException('external_storage_needs_setup');
            (new ExternalSchema($this->db))->verify();
        }catch(Throwable $e){
            echo '<p>'.esc_html__('External warehouse storage needs setup. Local warehouse operations remain available.','nalichno-inventory').'</p>';
            if(current_user_can('manage_options')){$this->start('setup');submit_button(__('Set up External warehouses','nalichno-inventory'));echo '</form>';}
            echo '</div>';return;
        }
        $service=new ExternalStock($this->db,new Commands($this->db));
        $id=WorkbenchUi::id('warehouse');
        if($id){$this->detail($service,$id);echo '</div>';return;}
        echo '<table class="widefat striped"><thead><tr><th>'.esc_html__('Warehouse','nalichno-inventory').'</th><th>'.esc_html__('Type','nalichno-inventory').'</th><th>'.esc_html__('Transfer lead time','nalichno-inventory').'</th><th>'.esc_html__('Website availability','nalichno-inventory').'</th><th>'.esc_html__('Status','nalichno-inventory').'</th></tr></thead><tbody>';
        // translators: 1: minimum working days; 2: maximum working days.
        foreach($service->warehouses()as$w){echo '<tr><td><a href="'.esc_url(self::url(['warehouse'=>$w['id']])).'">'.esc_html($w['name'].' · '.$w['code']).'</a></td><td>'.esc_html__('External','nalichno-inventory').'</td><td>'.esc_html(sprintf(__('%1$d–%2$d working days','nalichno-inventory'),$w['lead_min'],$w['lead_max'])).'</td><td>'.esc_html((int)$w['public_enabled']?__('Enabled for verified positive quantities','nalichno-inventory'):__('Not published','nalichno-inventory')).'</td><td>'.esc_html((int)$w['active']?__('Active','nalichno-inventory'):__('Archived','nalichno-inventory')).'</td></tr>';}
        echo '</tbody></table>';
        if(current_user_can(Permissions::MANAGE)){
            echo '<section class="nalichno-work-panel nalichno-work-catalogue"><h3>'.esc_html__('Create External warehouse','nalichno-inventory').'</h3><p>'.esc_html__('This creates an empty quantity-based warehouse, not another owned room. Enter the confirmed transfer lead time.','nalichno-inventory').'</p>';
            $this->start('create');$this->field('code',__('Warehouse code','nalichno-inventory'),'text','',['maxlength' => 64]);$this->field('name',__('Warehouse name','nalichno-inventory'),'text','',['maxlength' => 160]);$this->leads();$this->publish(false);submit_button(__('Create External warehouse','nalichno-inventory'));echo '</form></section>';
        }
        echo '</div>';
    }

    private function leads(?array $w=null):void
    {
        $this->field('lead_min',__('Minimum working days','nalichno-inventory'),'number',(string)($w['lead_min']??''),['min' => 1, 'max' => 365, 'step' => 1]);
        $this->field('lead_max',__('Maximum working days','nalichno-inventory'),'number',(string)($w['lead_max']??''),['min' => 1, 'max' => 365, 'step' => 1]);
    }

    private function publish(bool $checked):void
    {
        echo '<p><label><input type="checkbox" name="public_enabled" value="1"'.checked($checked,true,false).'> '.esc_html__('Publish availability and lead time when this warehouse has verified stock. Exact quantities remain private.','nalichno-inventory').'</label></p>';
    }

    private function detail(ExternalStock $service,int $id):void
    {
        $w=$service->warehouse($id);
        echo '<p><a href="'.esc_url(self::url()).'">← '.esc_html__('All external warehouses','nalichno-inventory').'</a></p><h3>'.esc_html($w['name'].' · '.$w['code']).'</h3><p>'.esc_html__('Type: External · quantities per item · no bins','nalichno-inventory').'</p>';
        if(current_user_can(Permissions::MANAGE))echo '<p><a class="button" href="'.esc_url(ReplenishmentScreen::url(['draft_warehouse'=>$id])).'">'.esc_html__('Plan replenishment','nalichno-inventory').'</a></p>';
        echo '<details class="nalichno-work-panel nalichno-work-catalogue"><summary>'.esc_html__('Warehouse settings and website publishing','nalichno-inventory').'</summary>';
        if(current_user_can(Permissions::MANAGE)){
            $this->start('configure',['warehouse'=>$id,'version'=>$w['version']]);$this->field('name',__('Warehouse name','nalichno-inventory'),'text',$w['name'],['maxlength' => 160]);$this->leads($w);$this->publish((bool)$w['public_enabled']);
            echo '<p><label><input type="checkbox" name="active" value="1"'.checked((bool)$w['active'],true,false).'> '.esc_html__('Active external warehouse','nalichno-inventory').'</label></p><p class="description">'.esc_html__('Archiving hides external availability and blocks receiving; all quantities and history are retained.','nalichno-inventory').'</p>';
            $this->field('reason',__('Reason / reference','nalichno-inventory'),'text','',['maxlength' => 255]);submit_button(__('Save external warehouse','nalichno-inventory'),'secondary');echo '</form>';
        // translators: 1: minimum working days; 2: maximum working days.
        }else{echo '<p>'.esc_html(sprintf(__('%1$d–%2$d working days','nalichno-inventory'),$w['lead_min'],$w['lead_max'])).'</p>';}
        echo '</details><form method="get" class="nalichno-work-filters"><input type="hidden" name="page" value="nalichno-inventory"><input type="hidden" name="tab" value="external"><input type="hidden" name="warehouse" value="'.esc_attr((string)$id).'"><div><label>'.esc_html__('Find an exact product, variation or SKU','nalichno-inventory').' <input type="search" name="external_query" value="'.esc_attr(WorkbenchUi::value('external_query')).'" maxlength="160"></label></div>';submit_button(__('Find product','nalichno-inventory'),'secondary','search',false);echo '</form>';
        $pid=WorkbenchUi::id('product_id');
        if($pid){$this->receipt($service,$w,$pid);return;}
        $query=WorkbenchUi::value('external_query');
        if($query!==''){
            echo '<ul>';foreach(Catalogue::search($query)as$p)echo '<li><a href="'.esc_url(self::url(['warehouse'=>$id,'product_id'=>$p->get_id(),'external_query'=>$query])).'">'.esc_html(Catalogue::label($p)).'</a></li>';echo '</ul>';return;
        }
        $t=$this->db->table('external_balances');$page=WorkbenchUi::page('external_page');$total=(int)$this->db->scalar("SELECT COUNT(*) FROM `$t` WHERE warehouse_id=%d",[$id]);$pages=max(1,(int)ceil($total/20));$page=min($page,$pages);
        $items=$this->db->rows("SELECT * FROM `$t` WHERE warehouse_id=%d ORDER BY product_id LIMIT 20 OFFSET %d",[$id,($page-1)*20]);
        echo '<h3>'.esc_html__('External items','nalichno-inventory').'</h3><table class="widefat striped"><thead><tr><th>'.esc_html__('Product','nalichno-inventory').'</th><th>'.esc_html__('External quantity','nalichno-inventory').'</th><th>'.esc_html__('Updated','nalichno-inventory').'</th></tr></thead><tbody>';
        foreach($items as$b){$p=wc_get_product((int)$b['product_id']);echo '<tr><td><a href="'.esc_url(self::url(['warehouse'=>$id,'product_id'=>$b['product_id']])).'">'.esc_html($p?Catalogue::label($p):'#'.$b['product_id']).'</a></td><td>'.(int)$b['quantity'].'</td><td>'.esc_html($b['updated_at']).'</td></tr>';}
        echo '</tbody></table>';WorkbenchUi::pagination(['total'=>$total,'page'=>$page,'pages'=>$pages],'external',['warehouse'=>$id],'external_page');
    }

    private function receipt(ExternalStock $service,array $w,int $id):void
    {
        try{$p=$service->eligible($id);}catch(Throwable $e){echo '<p>'.esc_html(self::message($e instanceof StorageException?$e->getMessage():'invalid_product')).'</p>';return;}
        $row=null;foreach($service->items($id)as$b)if((int)$b['warehouse_id']===(int)$w['id'])$row=$b;
        echo '<h3>'.esc_html(Catalogue::label($p)).'</h3><p><strong>'.esc_html__('External quantity','nalichno-inventory').': '.(int)($row['quantity']??0).'</strong></p><p>'.esc_html__('Record only a verified receipt for this external warehouse. Local stock, local picking and checkout limits are not changed.','nalichno-inventory').'</p>';
        $legacy=$p->get_meta('_ironlogic_second_warehouse_quantity');
        if(is_scalar($legacy)&&(string)$legacy!=='')echo '<p class="notice notice-warning">'.esc_html__('Legacy external quantity (unverified; not imported):','nalichno-inventory').' '.esc_html((function_exists('mb_substr')?mb_substr((string)$legacy,0,160,'UTF-8'):substr((string)$legacy,0,160))).'</p>';
        if(current_user_can(Permissions::MANAGE)&&current_user_can('edit_post',$id)&&(int)$w['active']){
            $this->start('receive',['warehouse'=>$w['id'],'product_id'=>$id,'version'=>$row['version']??0,'identity'=>Imports::identity($p)]);
            $this->field('quantity',__('Units received at external warehouse','nalichno-inventory'),'number','',['min' => 1, 'max' => 1000000000, 'step' => 1]);$this->field('reason',__('Reason','nalichno-inventory'),'text','',['maxlength' => 255]);$this->field('reference',__('Receipt / evidence reference','nalichno-inventory'),'text','',['maxlength' => 191]);
            echo '<p><label><input type="checkbox" name="confirmed" value="1" required> '.esc_html__('I verified the exact item, external warehouse and received quantity. This is not a local stock receipt.','nalichno-inventory').'</label></p>';submit_button(__('Receive external quantity','nalichno-inventory'));echo '</form>';
            echo '<details><summary>'.esc_html__('Verify or correct the external count','nalichno-inventory').'</summary><p>'.esc_html__('Use a verified current count to reduce external stock or reconfirm an item after its identity changes. Local stock is unchanged.','nalichno-inventory').'</p>';
            $this->start('count',['warehouse'=>$w['id'],'product_id'=>$id,'version'=>$row['version']??0,'identity'=>Imports::identity($p)]);
            $this->field('quantity',__('Verified external count','nalichno-inventory'),'number','',['min' => 0, 'max' => 1000000000, 'step' => 1]);$this->field('reason',__('Reason','nalichno-inventory'),'text','',['maxlength' => 255]);$this->field('reference',__('Receipt / evidence reference','nalichno-inventory'),'text','',['maxlength' => 191]);
            echo '<p><label><input type="checkbox" name="confirmed" value="1" required> '.esc_html__('I verified the exact item and complete external count. This is not a local stock correction.','nalichno-inventory').'</label></p>';submit_button(__('Record verified external count','nalichno-inventory'),'secondary');echo '</form></details>';

        }
        echo '<h3>'.esc_html__('External movement history','nalichno-inventory').'</h3><table class="widefat striped"><thead><tr>';
        foreach([__('UTC time','nalichno-inventory'),__('Operation','nalichno-inventory'),__('Units','nalichno-inventory'),__('External balance','nalichno-inventory'),__('Reason / reference','nalichno-inventory'),__('Actor ID','nalichno-inventory')]as$label)echo '<th>'.esc_html($label).'</th>';
        echo '</tr></thead><tbody>';
        $hp=WorkbenchUi::page('external_history_page');$rows=$service->history((int)$w['id'],$id,$hp);
        foreach($rows as$r){echo '<tr>';foreach([$r['created_at'],$r['kind'],$r['quantity'],$r['after_quantity'],$r['reason'].' / '.$r['reference'],$r['actor_id']]as$v)echo '<td>'.esc_html((string)$v).'</td>';echo '</tr>';}
        echo '</tbody></table><p>';
        if($hp>1)echo '<a class="button" href="'.esc_url(self::url(['warehouse'=>$w['id'],'product_id'=>$id,'external_history_page'=>$hp-1])).'">'.esc_html__('Previous page','nalichno-inventory').'</a> ';
        if(count($rows)===20)echo '<a class="button" href="'.esc_url(self::url(['warehouse'=>$w['id'],'product_id'=>$id,'external_history_page'=>$hp+1])).'">'.esc_html__('Next page','nalichno-inventory').'</a>';
        echo '</p>';
    }

    private static function number(string $key):int
    {
        $v=Request::post($key);if(!ctype_digit($v)||strlen($v)>10)throw new StorageException('invalid_external_details');return (int)$v;
    }

    public function action():void
    {
        if(!Request::isPost()||!current_user_can(Permissions::MANAGE))wp_die(esc_html__('You do not have permission to manage external stock.','nalichno-inventory'),'', ['response'=>403]);
        check_admin_referer('nalichno_external');$notice='saved';$id=0;$pid=0;
        try{
            $operation=Request::post('operation');$actor=get_current_user_id();$key=Request::post('key');$svc=new ExternalStock($this->db,new Commands($this->db));
            if($operation==='setup'){
                if(!current_user_can('manage_options'))throw new StorageException('external_permission_denied');
                (new ExternalSchema($this->db))->install();$notice='setup';
            }elseif($operation==='create'){$r=$svc->create(Request::post('code'),Request::post('name'),self::number('lead_min'),self::number('lead_max'),Request::post('public_enabled')==='1',$key,$actor);$id=$r['warehouse_id'];}
            elseif($operation==='configure'){$id=self::number('warehouse');$svc->configure($id,self::number('version'),Request::post('name'),self::number('lead_min'),self::number('lead_max'),Request::post('active')==='1',Request::post('public_enabled')==='1',Request::post('reason'),$key,$actor);}
            elseif(in_array($operation,['receive','count'],true)){
                $id=self::number('warehouse');$pid=self::number('product_id');if(Request::post('confirmed')!=='1')throw new StorageException('external_confirmation_required');
                $svc->{$operation}($id,$pid,self::number('version'),self::number('quantity'),Request::post('reason'),Request::post('reference'),Request::post('identity'),$key,$actor);
                clean_post_cache($pid);wc_delete_product_transients($pid);$notice='received';
            }else{throw new StorageException('invalid_external_details');}
            if($operation==='configure')foreach($this->db->rows('SELECT product_id FROM `'.$this->db->table('external_balances').'` WHERE warehouse_id=%d',[$id])as$r){clean_post_cache((int)$r['product_id']);wc_delete_product_transients((int)$r['product_id']);}
        }catch(Throwable $e){$notice=$e instanceof StorageException?$e->getMessage():'external_failed';}
        wp_safe_redirect(self::url(array_filter(['warehouse'=>$id,'product_id'=>$pid,'external_notice'=>$notice])));exit;
    }
}
