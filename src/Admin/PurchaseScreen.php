<?php

declare(strict_types=1);
namespace OctavaWMS\WooCommerceInventory\Admin;

use OctavaWMS\WooCommerceInventory\{Catalogue,Permissions};
use OctavaWMS\WooCommerceInventory\Purchasing\{PurchaseSchema,Purchases};
use OctavaWMS\WooCommerceInventory\Storage\{Commands,Database,Stock,StorageException};
use Throwable;

final class PurchaseScreen
{
    public function __construct(private readonly Database $db) {}
    public static function url(array $args=[]):string {return WorkbenchUi::url('purchases',$args);}
    public static function states():array {return ['draft'=>__('Draft','nalichno-inventory'),'confirmed'=>__('Confirmed','nalichno-inventory'),'partial'=>__('Partially received','nalichno-inventory'),'received'=>__('Received','nalichno-inventory'),'closed'=>__('Closed','nalichno-inventory'),'cancelled'=>__('Cancelled','nalichno-inventory')];}
    public static function message(string $code):string
    {
        return match($code){
            'stale_purchase','catalogue_changed'=>__('The document or exact item changed. Refresh and review before continuing.','nalichno-inventory'),
            'purchase_over_receipt'=>__('Receipt exceeds outstanding units. Record extra units in a separate direct delivery.','nalichno-inventory'),
            'purchase_over_allocation','purchase_allocation_exceeds_receipt'=>__('Allocation exceeds this document’s received units.','nalichno-inventory'),
            'purchase_reference_used','command_conflict'=>__('This reference or request was already used. Review history before retrying.','nalichno-inventory'),
            'purchase_transition_blocked'=>__('This action is unavailable at the current stage. Finish receiving and allocation before closing.','nalichno-inventory'),
            'import_review_required','product_identity_or_condition_pending'=>__('This item is held for import, identity or condition review. No stock was posted.','nalichno-inventory'),
            'inactive_location','invalid_parent'=>__('The destination bin or room is inactive. Choose an active bin.','nalichno-inventory'),
            'purchase_permission_denied'=>__('You do not have permission to change inventory.','nalichno-inventory'),
            default=>__('The operation could not be completed. Check the document, quantities, reference and bins.','nalichno-inventory')
        };
    }
    private static function value(string $key):string {return WorkbenchUi::value($key, 200);}
    private static function number(mixed $v,bool $zero=false):int {if(!is_string($v)&&!is_int($v))throw new StorageException('invalid_quantity');return Stock::quantity((string)$v,$zero);}
    private function button(string $op,string $label):void {echo '<button type="button" class="button nalichno-po-operation" data-op="'.esc_attr($op).'">'.esc_html($label).'</button>';}
    public function render():void
    {
        if(!current_user_can(Permissions::VIEW))return;
        echo '<div class="nalichno-purchases" data-endpoint="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr(wp_create_nonce('nalichno_purchase')).'" data-actor="'.(int)get_current_user_id().'" data-document="'.absint(self::value('purchase_id')).'"><div class="nalichno-po-feedback" role="status" aria-live="polite"></div><div class="nalichno-po-pending" hidden></div>';
        try{
            if((int)get_option(PurchaseSchema::OPTION)!==PurchaseSchema::VERSION)throw new StorageException('purchase_setup_required');(new PurchaseSchema($this->db))->verify();
        }catch(Throwable){echo '<p>'.esc_html__('Set up purchase-order storage. This creates empty local tables without changing stock.','nalichno-inventory').'</p>';if(current_user_can('manage_options'))$this->button('setup',__('Set up purchase orders','nalichno-inventory'));echo '</div>';return;}
        $service=new Purchases($this->db,new Commands($this->db));$id=absint(self::value('purchase_id'));
        echo '<div class="nalichno-po-toolbar"><a class="button" href="'.esc_url(self::url()).'">'.esc_html__('All deliveries','nalichno-inventory').'</a>';
        if(current_user_can(Permissions::MANAGE))echo '<a class="button button-primary" href="'.esc_url(self::url(['new'=>'planned'])).'">'.esc_html__('New purchase order','nalichno-inventory').'</a><a class="button" href="'.esc_url(self::url(['new'=>'direct'])).'">'.esc_html__('Receive delivery','nalichno-inventory').'</a>';
        echo '<a class="button nalichno-po-refresh" href="'.esc_url(self::url($id?['purchase_id'=>$id]:[])).'">'.esc_html__('Refresh','nalichno-inventory').'</a></div>';
        try{
            if($id)$this->detail($service,$service->get($id));
            elseif(in_array(self::value('new'),['planned','direct'],true)&&current_user_can(Permissions::MANAGE))$this->editor(['id'=>0,'version'=>0,'type'=>self::value('new'),'supplier'=>'','reference'=>'','expected_date'=>'','notes'=>'','lines'=>[]]);
            else $this->listing($service);
        }catch(Throwable $e){echo '<p>'.esc_html(self::message($e instanceof StorageException?$e->getMessage():'' )).'</p>';}
        echo '<section class="nalichno-po-review" hidden aria-label="'.esc_attr__('Review before posting','nalichno-inventory').'"></section><noscript><p>'.esc_html__('Enable JavaScript for purchase-order editing. Existing warehouse receiving remains available.','nalichno-inventory').'</p></noscript></div>';
    }
    private function listing(Purchases $service):void
    {
        echo '<form method="get" class="nalichno-po-filters"><input type="hidden" name="page" value="nalichno-inventory"><input type="hidden" name="tab" value="purchases">';
        foreach(['purchase_query'=>__('Search documents or products','nalichno-inventory'),'created_from'=>__('Created from','nalichno-inventory'),'created_to'=>__('Created to','nalichno-inventory')]as$key=>$label)echo '<label>'.esc_html($label).'<input type="'.($key==='purchase_query'?'search':'date').'" name="'.esc_attr($key).'" value="'.esc_attr(self::value($key)).'"></label>';
        echo '<label>'.esc_html__('Status','nalichno-inventory').'<select name="purchase_state"><option value="">'.esc_html__('All','nalichno-inventory').'</option>';foreach(self::states()as$key=>$label)echo '<option value="'.esc_attr($key).'"'.selected(self::value('purchase_state'),$key,false).'>'.esc_html($label).'</option>';echo '</select></label><button class="button">'.esc_html__('Filter','nalichno-inventory').'</button></form>';
        $page=max(1,absint(self::value('purchase_page')));$rows=$service->listing(self::value('purchase_query'),self::value('purchase_state'),self::value('created_from'),self::value('created_to'),$page);
        echo '<div class="nalichno-po-scroll"><table class="widefat striped"><thead><tr>';foreach([__('Document','nalichno-inventory'),__('Type','nalichno-inventory'),__('Supplier / reference','nalichno-inventory'),__('Status','nalichno-inventory'),__('Expected','nalichno-inventory'),__('Received','nalichno-inventory'),__('Awaiting allocation','nalichno-inventory'),__('Created','nalichno-inventory')]as$l)echo '<th>'.esc_html($l).'</th>';echo '</tr></thead><tbody>';
        foreach($rows as$r){$t=Purchases::totals($r);echo '<tr><td><a href="'.esc_url(self::url(['purchase_id'=>$r['id']])).'">PO-'.(int)$r['id'].'</a></td>';foreach([$r['type']==='planned'?__('Purchase order','nalichno-inventory'):__('Direct delivery','nalichno-inventory'),trim($r['supplier'].' / '.$r['reference'],' /'),self::states()[$r['state']],$r['type']==='planned'?$t['expected']:'—',$t['received'],$t['pending'],$r['created_at']]as$v)echo '<td>'.esc_html((string)$v).'</td>';echo '</tr>';}
        if(!$rows)echo '<tr><td colspan="8">'.esc_html__('No deliveries found.','nalichno-inventory').'</td></tr>';echo '</tbody></table></div><p>';
        $args=['purchase_query'=>self::value('purchase_query'),'purchase_state'=>self::value('purchase_state'),'created_from'=>self::value('created_from'),'created_to'=>self::value('created_to')];
        if($page>1)echo '<a class="button" href="'.esc_url(self::url($args+['purchase_page'=>$page-1])).'">'.esc_html__('Previous page','nalichno-inventory').'</a> ';
        if(count($rows)===20)echo '<a class="button" href="'.esc_url(self::url($args+['purchase_page'=>$page+1])).'">'.esc_html__('Next page','nalichno-inventory').'</a>';echo '</p>';
    }
    private function editor(array $r):void
    {
        if (!$r['id'] && ($pid=absint(self::value('draft_product'))) && current_user_can('edit_post',$pid)) { $p=Catalogue::product($pid);$r['lines'][$pid]=['expected'=>$r['type']==='planned'?1:null,'label'=>Catalogue::label($p)]; }
        echo '<section class="nalichno-po-editor" data-id="'.(int)$r['id'].'" data-version="'.(int)$r['version'].'" data-type="'.esc_attr($r['type']).'"><h3>'.esc_html($r['type']==='planned'?__('Purchase order draft','nalichno-inventory'):__('Direct delivery draft','nalichno-inventory')).'</h3><p>'.esc_html__('Saving a draft does not receive stock.','nalichno-inventory').'</p><div class="nalichno-po-meta">';
        foreach(['supplier'=>__('Supplier (optional)','nalichno-inventory'),'reference'=>__('Supplier reference (optional)','nalichno-inventory'),'expected_date'=>__('Expected date','nalichno-inventory'),'notes'=>__('Notes','nalichno-inventory')]as$key=>$label)echo '<label>'.esc_html($label).'<input data-meta="'.esc_attr($key).'" type="'.($key==='expected_date'?'date':'text').'" maxlength="'.($key==='notes'?2000:($key==='supplier'?160:191)).'" value="'.esc_attr($r[$key]).'"></label>';
        echo '</div><label>'.esc_html__('Find product or variation by name, SKU or ID','nalichno-inventory').'<input class="nalichno-po-product-search" type="search" maxlength="200" autocomplete="off"></label><button type="button" class="button nalichno-po-search">'.esc_html__('Search products','nalichno-inventory').'</button> <a href="'.esc_url(admin_url('post-new.php?post_type=product')).'" target="_blank" rel="noopener">'.esc_html__('Create product in WooCommerce','nalichno-inventory').'</a><div class="nalichno-po-results" role="status"></div><div class="nalichno-po-scroll"><table class="widefat"><thead><tr><th>'.esc_html__('Exact item','nalichno-inventory').'</th><th>'.esc_html__('Expected units','nalichno-inventory').'</th><th></th></tr></thead><tbody class="nalichno-po-draft-lines">';
        foreach($r['lines']as$pid=>$l){echo '<tr data-product="'.(int)$pid.'"><td>'.esc_html($l['label']).'</td><td><input type="number" class="nalichno-po-expected" aria-label="'.esc_attr__('Expected units','nalichno-inventory').'" min="1" max="1000000000" value="'.(int)($l['expected']??1).'"'.($r['type']==='direct'?' disabled':'').'></td><td><button type="button" class="button nalichno-po-remove">'.esc_html__('Remove','nalichno-inventory').'</button></td></tr>';}
        echo '</tbody></table></div><p><button type="button" class="button button-primary nalichno-po-save">'.esc_html__('Save draft','nalichno-inventory').'</button></p></section>';
    }
    private function detail(Purchases $service,array $r):void
    {
        $t=Purchases::totals($r);echo '<header class="nalichno-po-heading"><h3>PO-'.(int)$r['id'].' <span class="nalichno-po-status">'.esc_html(self::states()[$r['state']]).'</span></h3><p>'.esc_html($r['type']==='planned'?__('Purchase order','nalichno-inventory'):__('Direct delivery','nalichno-inventory')).' · '.esc_html($r['supplier']).' · '.esc_html($r['reference']).'</p>';if($r['expected_date'])echo '<p>'.esc_html__('Expected date','nalichno-inventory').': '.esc_html($r['expected_date']).'</p>';if($r['notes'])echo '<p>'.esc_html($r['notes']).'</p>';echo '</header><div class="nalichno-po-stats">';
        foreach([__('Expected','nalichno-inventory')=>$r['type']==='planned'?$t['expected']:'—',__('Received','nalichno-inventory')=>$t['received'],__('Awaiting allocation','nalichno-inventory')=>$t['pending']]as$l=>$q)echo '<div><span>'.esc_html($l).'</span><strong>'.esc_html((string)$q).'</strong></div>';echo '</div><nav class="nalichno-po-tabs">';
        $pane=self::value('purchase_view');if(!in_array($pane,['products','receive','allocation','history'],true))$pane='products';
        foreach(['products'=>__('Products','nalichno-inventory'),'receive'=>__('Receive','nalichno-inventory'),'allocation'=>__('Allocation','nalichno-inventory'),'history'=>__('History','nalichno-inventory')]as$key=>$label)echo '<a '.($pane===$key?'aria-current="page" ':'').'href="'.esc_url(self::url(['purchase_id'=>$r['id'],'purchase_view'=>$key])).'">'.esc_html($label).'</a>';echo '</nav>';
        if($pane==='history'){
            echo '<div class="nalichno-po-history">';foreach($service->history((int)$r['id'])as$e){echo '<article><strong>'.esc_html($this->operationLabel($e['operation'])).'</strong> · '.esc_html($e['created_at']).' UTC · '.esc_html__('Actor ID','nalichno-inventory').': '.(int)$e['actor_id'];if(!str_starts_with($e['reference'],'@'))echo ' · '.esc_html($e['reference']);$d=json_decode($e['details'],true,512,JSON_THROW_ON_ERROR);if(isset($d['reason']))echo '<p>'.esc_html($d['reason']).'</p>';foreach(($d['lines']??[])as$pid=>$line){echo '<p>'.esc_html($r['lines'][$pid]['label']??('#'.$pid));if(isset($line['quantity']))echo ' × '.(int)$line['quantity'];foreach(($line['bins']??[])as$bin=>$q)echo ' · '.esc_html($this->binLabel((int)$bin)).': '.(int)$q;echo '</p>';}echo '</article>'; }echo '</div>';
        }else{
            if(!($pane==='products'&&$r['state']==='draft'&&current_user_can(Permissions::MANAGE)))$this->products($r);
            if($pane==='products'&&$r['state']==='draft'&&current_user_can(Permissions::MANAGE))$this->editor($r);
            if(in_array($pane,['receive','allocation'],true)&&current_user_can(Permissions::MANAGE))$this->movementForm($r,$pane==='receive');
        }
        $canCancel=in_array($r['state'],['draft','confirmed'],true)&&$t['received']===0;
        $canStop=$r['type']==='planned'&&$r['state']==='partial';
        $canConfirm=$r['state']==='draft'&&$r['type']==='planned';
        $canClose=$r['state']==='received'&&$t['pending']===0;
        if(current_user_can(Permissions::MANAGE)&&($canCancel||$canStop||$canConfirm||$canClose)){
            echo '<div class="nalichno-po-state-actions" data-id="'.(int)$r['id'].'" data-version="'.(int)$r['version'].'">';if($canCancel||$canStop)echo '<label>'.esc_html__('Reason for cancellation or short delivery','nalichno-inventory').'<input class="nalichno-po-reason" maxlength="191"></label>';
            if($r['state']==='draft'&&$r['type']==='planned')$this->button('confirm',__('Confirm purchase order','nalichno-inventory'));
            if(in_array($r['state'],['draft','confirmed'],true)&&$t['received']===0)$this->button('cancel',__('Cancel document','nalichno-inventory'));
            if($r['type']==='planned'&&$r['state']==='partial')$this->button('stop',__('Stop remaining deliveries','nalichno-inventory'));
            if($r['state']==='received'&&$t['pending']===0)$this->button('close',__('Close document','nalichno-inventory'));echo '</div>';
        }
    }
    private function products(array $r):void
    {
        echo '<div class="nalichno-po-scroll"><table class="widefat striped"><thead><tr>';foreach([__('Product','nalichno-inventory'),__('Expected','nalichno-inventory'),__('Received','nalichno-inventory'),__('Outstanding','nalichno-inventory'),__('Allocated','nalichno-inventory'),__('Cancelled units','nalichno-inventory')]as$l)echo '<th>'.esc_html($l).'</th>';echo '</tr></thead><tbody>';
        foreach($r['lines']as$pid=>$l){$p=wc_get_product($pid);echo '<tr><td>'.($p?wp_kses_post($p->get_image([36,36])):'').'<a href="'.esc_url(admin_url('post.php?post='.$pid.'&action=edit')).'">'.esc_html($l['label']).'</a></td>';foreach([$l['expected']??'—',$l['received'],$l['expected']===null?'—':$l['expected']-$l['received']-$l['cancelled'],$l['allocated'],$l['cancelled']]as$q)echo '<td>'.esc_html((string)$q).'</td>';echo '</tr>';}echo '</tbody></table></div>';
    }
    private ?array $binCache=null;
    private function bins():array
    {
        if($this->binCache!==null)return $this->binCache;$t=$this->db->table('locations');
        return $this->binCache=array_map(static fn($b)=>['id'=>(int)$b['id'],'code'=>$b['code'],'name'=>$b['name'],'label'=>$b['room_code'].' / '.$b['code']],$this->db->rows("SELECT b.id,b.code,b.name,r.code AS room_code FROM `$t` b JOIN `$t` r ON r.id=b.parent_id WHERE b.kind='bin' AND b.active=1 AND r.kind='room' AND r.active=1 ORDER BY r.code,b.code,b.id"));
    }
    private function binLabel(int $id):string {foreach($this->bins()as$b)if($b['id']===$id)return $b['label'];return '#'.$id;}
    private function movementForm(array $r,bool $receipt):void
    {
        $allowed=$receipt?(($r['type']==='direct'&&$r['state']==='draft')||($r['type']==='planned'&&in_array($r['state'],['confirmed','partial'],true))):in_array($r['state'],['partial','received'],true);
        if(!$allowed){echo '<p>'.esc_html(self::message('purchase_transition_blocked')).'</p>';return;}
        if(!$receipt&&Purchases::totals($r)['pending']===0){echo '<p>'.esc_html__('No units awaiting allocation.','nalichno-inventory').'</p>';return;}
        $bins=$this->bins();echo '<section class="nalichno-po-movement" data-id="'.(int)$r['id'].'" data-version="'.(int)$r['version'].'" data-operation="'.($receipt?'receive':'allocate').'"><h3>'.esc_html($receipt?__('Receive delivery','nalichno-inventory'):__('Allocate received units','nalichno-inventory')).'</h3><p>'.esc_html__('Enter only verified actual units. Bin selection never posts stock; review and explicitly confirm the operation.','nalichno-inventory').'</p><span class="nalichno-po-bin-data" hidden>'.esc_html(wp_json_encode($bins, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)).'</span>';
        foreach($r['lines']as$pid=>$l){$remaining=$receipt?($l['expected']===null?Stock::MAX_QUANTITY:$l['expected']-$l['received']-$l['cancelled']):$l['received']-$l['allocated'];if($remaining<1)continue;echo '<div class="nalichno-po-item" data-product="'.(int)$pid.'"><h4>'.esc_html($l['label']).'</h4><label>'.esc_html($receipt?__('Actual received units','nalichno-inventory'):__('Units to allocate','nalichno-inventory')).'<input class="nalichno-po-actual" type="number" min="1" max="'.(int)$remaining.'" step="1" inputmode="numeric"></label><p class="description">'.esc_html($receipt?__('Default destination: Unallocated units','nalichno-inventory'):__('Choose bins for this document’s received units.','nalichno-inventory')).'</p><div class="nalichno-po-splits"></div><button type="button" class="button nalichno-po-add-bin">'.esc_html__('Add bin allocation','nalichno-inventory').'</button></div>';}
        echo '<label>'.esc_html__('Delivery / evidence reference','nalichno-inventory').'<input class="nalichno-po-evidence" maxlength="191" required></label><p><button type="button" class="button button-primary nalichno-po-preview">'.esc_html__('Review before posting','nalichno-inventory').'</button></p></section>';
    }
    private function operationLabel(string $op):string {return match($op){'draft'=>__('Create draft','nalichno-inventory'),'edit'=>__('Save draft','nalichno-inventory'),'confirm'=>__('Confirm purchase order','nalichno-inventory'),'receive'=>__('Receive','nalichno-inventory'),'allocate'=>__('Allocate received units','nalichno-inventory'),'stop'=>__('Stop remaining deliveries','nalichno-inventory'),'cancel'=>__('Cancel document','nalichno-inventory'),'close'=>__('Close document','nalichno-inventory'),default=>$op};}
    private function review(array $r,array $lines,bool $receipt,string $ref):string
    {
        ob_start();echo '<h3>'.esc_html__('Review before posting','nalichno-inventory').' · PO-'.(int)$r['id'].'</h3><p>'.esc_html($ref).'</p><table class="widefat"><thead><tr><th>'.esc_html__('Product','nalichno-inventory').'</th><th>'.esc_html__('Units','nalichno-inventory').'</th><th>'.esc_html__('Destination','nalichno-inventory').'</th></tr></thead><tbody>';foreach($lines as$pid=>$l){echo '<tr><td>'.esc_html($r['lines'][$pid]['label']).'</td><td>'.(int)$l['quantity'].'</td><td>';foreach($l['bins']as$bin=>$q)echo esc_html($this->binLabel($bin)).': '.(int)$q.'<br>';$free=$l['quantity']-array_sum($l['bins']);if($free)echo esc_html__('Unallocated units','nalichno-inventory').': '.esc_html((string)$free);echo '</td></tr>';}
        echo '</tbody></table><p>'.esc_html($receipt?__('Confirm only goods physically received and verified. This action changes warehouse quantities.','nalichno-inventory'):__('Allocation moves received units into bins. The physical total is unchanged.','nalichno-inventory')).'</p><button type="button" class="button button-primary nalichno-po-commit">'.esc_html($receipt?(array_sum(array_map(static fn($l)=>array_sum($l['bins']),$lines))?__('Receive & allocate','nalichno-inventory'):__('Receive','nalichno-inventory')):__('Allocate received units','nalichno-inventory')).'</button> <button type="button" class="button nalichno-po-back">'.esc_html__('Back to editing','nalichno-inventory').'</button>';return ob_get_clean();
    }
    private static function rows(array $payload, string $key): array
    {
        $rows = $payload[$key] ?? [];
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new StorageException('invalid_purchase_lines');
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new StorageException('invalid_purchase_lines');
            }
        }
        return $rows;
    }

    public function request():array
    {
        if (!Request::isPost() || !current_user_can(Permissions::MANAGE)) {
            throw new StorageException('purchase_permission_denied');
        }
        $nonce = Request::post('nonce');
        if (!wp_verify_nonce($nonce, 'nalichno_purchase')) {
            throw new StorageException('purchase_permission_denied');
        }
        $op = Request::post('operation');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Decode the bounded JSON intact, then validate its fields before use.
        $raw = isset($_POST['payload']) && is_string($_POST['payload']) ? wp_unslash($_POST['payload']) : '{}';
        if (strlen($raw) > 200000) {
            throw new StorageException('invalid_purchase_lines');
        }
        $p = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($p)) {
            throw new StorageException('invalid_purchase_lines');
        }
        if($op==='search'){$out=[];foreach(Catalogue::search(Purchases::text($p['query']??'',200))as$item)if(current_user_can('edit_post',$item->get_id()))$out[]=['id'=>$item->get_id(),'label'=>Catalogue::label($item),'sku'=>$item->get_sku()];return ['products'=>$out];}
        if($op==='setup'){if(!current_user_can('manage_options'))throw new StorageException('purchase_permission_denied');(new PurchaseSchema($this->db))->install();return ['url'=>self::url()];}
        $id=self::number($p['id']??'0',true);$version=self::number($p['version']??'0',true);$svc=new Purchases($this->db,new Commands($this->db));$actor=get_current_user_id();$key=isset($p['key'])&&is_string($p['key'])?$p['key']:'';
        if($op==='draft'){
            $items=[];foreach(self::rows($p,'items')as$row){$pid=self::number($row['product']??'');if(isset($items[$pid]))throw new StorageException('invalid_purchase_lines');$items[$pid]=self::number($row['quantity']??'',($p['type']??'')==='direct');}
            $result=$svc->draft($id,$version,$p['type']??'',$items,$p['meta']??[],$key,$actor);return ['url'=>self::url(['purchase_id'=>$result['id']])];
        }
        if(in_array($op,['preview','receive','allocate'],true)){
            $lines=[];foreach(self::rows($p,'lines')as$row){$pid=self::number($row['product']??'');if(isset($lines[$pid]))throw new StorageException('invalid_purchase_lines');$bins=[];foreach(self::rows($row,'bins')as$bin){$bid=self::number($bin['bin']??'');if(isset($bins[$bid]))throw new StorageException('invalid_purchase_lines');$bins[$bid]=self::number($bin['quantity']??'');}$lines[$pid]=['quantity'=>self::number($row['quantity']??''),'bins'=>$bins];}
            $receipt=($p['movement']??'')==='receive';$ref=Purchases::text($p['reference']??'',191,true);
            if($op==='preview'){$lines=$svc->preview($id,$version,$lines,$receipt);return ['review'=>$this->review($svc->get($id),$lines,$receipt,$ref)];}
            if(($p['confirmed']??false)!==true)throw new StorageException('purchase_confirmation_required');
            if(($op==='receive')!==$receipt)throw new StorageException('invalid_purchase_lines');$svc->post($id,$version,$lines,$receipt,$ref,$key,$actor);
        }else{
            if(($p['confirmed']??false)!==true)throw new StorageException('purchase_confirmation_required');$svc->transition($id,$version,$op,$p['reason']??'',$key,$actor);
        }
        return ['url'=>self::url(['purchase_id'=>$id,'purchase_view'=>in_array($op,['receive','allocate'],true)?'allocation':'products'])];
    }
    public function action():void
    {
        try{wp_send_json_success($this->request());}catch(Throwable $e){$code=$e instanceof StorageException?$e->getMessage():'';$uncertain=!($e instanceof StorageException)||in_array($code,['database_write_failed','database_read_failed'],true);wp_send_json_error(['message'=>self::message($code),'uncertain'=>$uncertain],409);}
    }
}
