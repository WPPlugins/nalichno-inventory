<?php

declare(strict_types=1);
namespace OctavaWMS\WooCommerceInventory\Admin;

use OctavaWMS\WooCommerceInventory\Permissions;
use OctavaWMS\WooCommerceInventory\External\ExternalStock;
use OctavaWMS\WooCommerceInventory\Replenishment\{ReplenishmentSchema, Transfers};
use OctavaWMS\WooCommerceInventory\Storage\{Commands, Database, Stock, StorageException};
use Throwable;

final class ReplenishmentScreen
{
    public function __construct(private readonly Database $db) {}
    public static function url(array $args=[]):string {return WorkbenchUi::url('replenishment',$args);}
    public static function states():array
    {
        return ['draft'=>__('Draft','nalichno-inventory'),'in_transit'=>__('In transit','nalichno-inventory'),'partial'=>__('Partially received','nalichno-inventory'),'awaiting_putaway'=>__('Awaiting putaway','nalichno-inventory'),'completed'=>__('Completed','nalichno-inventory'),'exception'=>__('Needs investigation','nalichno-inventory'),'cancelled'=>__('Cancelled','nalichno-inventory')];
    }
    private static function operations():array
    {
        return ['draft'=>__('Create draft','nalichno-inventory'),'depart'=>__('Confirm departure','nalichno-inventory'),'arrive'=>__('Confirm actual arrival','nalichno-inventory'),'putaway'=>__('Put away received units','nalichno-inventory'),'cancel'=>__('Cancel draft','nalichno-inventory'),'exception'=>__('Flag for investigation','nalichno-inventory')];
    }
    public static function message(string $code):string
    {
        return match($code){
            'saved'=>__('Transfer saved. Review its current quantities below.','nalichno-inventory'),
            'setup'=>__('Replenishment storage is ready. No stock changed.','nalichno-inventory'),
            'external_transfer_shortage'=>__('The external warehouse has insufficient verified stock. Nothing departed.','nalichno-inventory'),
            'transfer_over_receipt'=>__('Arrival exceeds the outstanding transit quantity. Review the received units.','nalichno-inventory'),
            'transfer_over_putaway','transfer_putaway_required'=>__('Use the linked transfer to put away its received units. Review the outstanding quantity.','nalichno-inventory'),
            'catalogue_changed','import_review_required','product_identity_or_condition_pending'=>__('The exact item needs identity or condition review. No movement was posted.','nalichno-inventory'),
            'transfer_reference_used','command_conflict'=>__('This reference or request was already used. Check history before trying a new operation.','nalichno-inventory'),
            'stale_transfer'=>__('The transfer changed. Reload and review before continuing.','nalichno-inventory'),
            'external_warehouse_inactive','inactive_location','invalid_parent'=>__('The warehouse or destination is inactive. Review the destination before continuing.','nalichno-inventory'),
            default=>__('The transfer operation could not be completed. Check the fields and history; no partial movement was posted.','nalichno-inventory'),
        };
    }
    private function start(string $operation,array $fields=[]):void
    {
        echo '<form class="nalichno-replenishment-form" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="nalichno_transfer"><input type="hidden" name="operation" value="'.esc_attr($operation).'"><input type="hidden" name="key" value="'.esc_attr('nalichno-transfer-'.wp_generate_uuid4()).'">';
        wp_nonce_field('nalichno_transfer');foreach($fields as$k=>$v)echo '<input type="hidden" name="'.esc_attr($k).'" value="'.esc_attr((string)$v).'">';
    }
    private function finish(string $label,bool $confirmation=true):void
    {
        if($confirmation){echo '<label class="nalichno-replenishment-confirm"><input type="checkbox" name="confirmed" value="1" required> '.esc_html__('I checked the exact items, quantities and movement evidence.','nalichno-inventory').'</label><label>'.esc_html__('Unique movement / evidence reference','nalichno-inventory').'<input name="reference" maxlength="191" required></label>';}
        submit_button($label,'primary');echo '</form>';
    }
    public function render():void
    {
        if(!current_user_can(Permissions::VIEW))return;
        echo '<div class="nalichno-workbench nalichno-replenishment"><header class="nalichno-work-heading"><div><h3>'.esc_html__('External → local replenishment','nalichno-inventory').'</h3><p>'.esc_html__('Draft → departure → actual arrival → bin putaway. Drafts do not reserve stock; only allocated local units can become available online.','nalichno-inventory').'</p></div></header>';
        if(($notice = WorkbenchUi::value('transfer_notice')) !== '')echo '<div class="notice notice-info"><p>'.esc_html(self::message(sanitize_key($notice))).'</p></div>';
        try{if((int)get_option(ReplenishmentSchema::OPTION,0)!==ReplenishmentSchema::VERSION)throw new StorageException('transfer_setup_required');(new ReplenishmentSchema($this->db))->verify();}
        catch(Throwable){echo '<p>'.esc_html__('Set up External warehouses first, then enable replenishment storage. Setup does not move stock.','nalichno-inventory').'</p>';if(current_user_can('manage_options')){$this->start('setup');$this->finish(__('Set up replenishment','nalichno-inventory'),false);}echo '</div>';return;}
        $service=new Transfers($this->db,new Commands($this->db));$id=WorkbenchUi::id('transfer_id');
        if($id){$this->detail($service,$id);echo '</div>';return;}
        $state=sanitize_key(WorkbenchUi::value('state'));$state=isset(self::states()[$state])?$state:'';$page=WorkbenchUi::page('transfer_page');
        echo '<nav class="nalichno-replenishment-filters"><a class="button" href="'.esc_url(self::url()).'">'.esc_html__('All transfers','nalichno-inventory').'</a> ';
        foreach(self::states()as$code=>$label)echo '<a class="button '.($code===$state?'button-primary':'').'" href="'.esc_url(self::url(['state'=>$code])).'">'.esc_html($label).'</a> ';echo '</nav><div class="nalichno-replenishment-table"><table class="widefat striped"><thead><tr>';
        foreach([__('Transfer','nalichno-inventory'),__('Source warehouse','nalichno-inventory'),__('Status','nalichno-inventory'),__('Reference','nalichno-inventory'),__('UTC time','nalichno-inventory')]as$l)echo '<th>'.esc_html($l).'</th>';echo '</tr></thead><tbody>';
        $rows=$service->listing($page,$state);foreach($rows as$r){echo '<tr><td><a href="'.esc_url(self::url(['transfer_id'=>$r['id']])).'">#'.esc_html($r['id']).'</a></td><td>'.wp_kses_post($this->source((int)$r['warehouse_id'])).'</td><td>'.esc_html(self::states()[$r['state']]??$r['state']).'</td><td>'.esc_html($r['reference']).'</td><td>'.esc_html($r['created_at']).'</td></tr>';}
        if(!$rows)echo '<tr><td colspan="5">'.esc_html__('No transfers in this view.','nalichno-inventory').'</td></tr>';echo '</tbody></table></div>';
        $this->pages($page,count($rows),20,'transfer_page',['state'=>$state]);
        if(current_user_can(Permissions::MANAGE))$this->draft();echo '</div>';
    }
    private function source(int $id):string
    {
        $w=(new ExternalStock($this->db,new Commands($this->db)))->warehouse($id);
        return '<a href="'.esc_url(ExternalScreen::url(['warehouse'=>$id])).'">'.esc_html($w['name'].' · '.$w['code']).'</a>';
    }
    private function draft():void
    {
        echo '<section class="nalichno-replenishment-card"><h3>'.esc_html__('New draft transfer','nalichno-inventory').'</h3><p>'.esc_html__('Use exact WooCommerce product or variation IDs. Review the named draft before confirming departure. No quantity changes on draft creation.','nalichno-inventory').'</p>';
        $this->start('draft');echo '<label>'.esc_html__('Source warehouse','nalichno-inventory').'<select name="warehouse" required><option value="">—</option>';
        foreach((new ExternalStock($this->db,new Commands($this->db)))->warehouses()as$w)if((int)$w['active'])echo '<option value="'.esc_attr($w['id']).'"'.selected((int)$w['id'],WorkbenchUi::id('draft_warehouse'),false).'>'.esc_html($w['name'].' · '.$w['code']).'</option>';echo '</select></label><label>'.esc_html__('Exact item ID and units, one ID:quantity per line (maximum 100)','nalichno-inventory').'<textarea name="lines" rows="5" placeholder="123:5&#10;456:2" required>'.esc_textarea(($pid=WorkbenchUi::id('draft_product'))?$pid.':1':'').'</textarea></label>';
        $this->finish(__('Create draft','nalichno-inventory'));echo '</section>';
    }
    private function detail(Transfers $service,int $id):void
    {
        $r=$service->get($id);echo '<p><a href="'.esc_url(self::url()).'">← '.esc_html__('All transfers','nalichno-inventory').'</a></p><h3>#'.esc_html((string)$id).' · '.esc_html(self::states()[$r['state']]??$r['state']).'</h3><p>'.wp_kses_post($this->source((int)$r['warehouse_id'])).' · '.esc_html($r['reference']).'</p><div class="nalichno-replenishment-table"><table class="widefat striped"><thead><tr>';
        foreach([__('Exact item','nalichno-inventory'),__('Planned','nalichno-inventory'),__('In transit','nalichno-inventory'),__('Received','nalichno-inventory'),__('Awaiting putaway','nalichno-inventory'),__('Put away','nalichno-inventory')]as$l)echo '<th>'.esc_html($l).'</th>';echo '</tr></thead><tbody>';
        foreach($r['lines']as$pid=>$l){echo '<tr><td><a href="'.esc_url(admin_url('post.php?post='.(int)$pid.'&action=edit')).'">'.esc_html($l['label'].' · #'.$pid).'</a></td>';foreach([$l['quantity'],$r['departed_at']===null?0:$l['quantity']-$l['received'],$l['received'],$l['received']-$l['putaway'],$l['putaway']]as$q)echo '<td>'.esc_html((string)$q).'</td>';echo '</tr>';}
        echo '</tbody></table></div>';
        if(current_user_can(Permissions::MANAGE)&&!in_array($r['state'],['completed','cancelled','exception'],true)){
            echo '<div class="nalichno-replenishment-actions">';
            if($r['state']==='draft'){$this->operation($r,'depart',__('Confirm departure','nalichno-inventory'),__('Subtract the planned units from External stock and record them in transit. Local stock does not increase.','nalichno-inventory'));$this->operation($r,'cancel',__('Cancel draft','nalichno-inventory'),__('Cancel this untouched draft without changing stock.','nalichno-inventory'));}
            if(in_array($r['state'],['in_transit','partial'],true))$this->operation($r,'arrive',__('Confirm actual arrival','nalichno-inventory'),__('Record only units physically received. They remain Unallocated and unavailable for checkout until putaway.','nalichno-inventory'));
            if(in_array($r['state'],['partial','awaiting_putaway'],true)&&array_sum(array_column($r['lines'],'received'))>array_sum(array_column($r['lines'],'putaway')))$this->operation($r,'putaway',__('Put away received units','nalichno-inventory'),__('Allocate received units into an active Room → Bin. Existing enrollment rules determine online availability.','nalichno-inventory'));
            $this->operation($r,'exception',__('Flag for investigation','nalichno-inventory'),__('Stop further movements for review. No goods are restored or written off. Resolution requires a separately verified decision.','nalichno-inventory'));echo '</div>';
        }
        if($r['state']==='exception')echo '<div class="notice notice-warning inline"><p>'.esc_html__('Movements are stopped for investigation. Outstanding transit and Unallocated goods remain recorded; no automatic stock correction applies.','nalichno-inventory').'</p></div>';
        echo '<h3>'.esc_html__('Transfer history','nalichno-inventory').'</h3><div class="nalichno-replenishment-table"><table class="widefat striped"><thead><tr>';
        foreach([__('UTC time','nalichno-inventory'),__('Operation','nalichno-inventory'),__('Actor ID','nalichno-inventory'),__('Reference','nalichno-inventory'),__('Details','nalichno-inventory')]as$l)echo '<th>'.esc_html($l).'</th>';echo '</tr></thead><tbody>';
        $page=WorkbenchUi::page('transfer_history_page');$events=$service->history($id,$page);foreach($events as$event){echo '<tr>';foreach([$event['created_at'],self::operations()[$event['operation']]??$event['operation'],$event['actor_id'],$event['reference']]as$v)echo '<td>'.esc_html((string)$v).'</td>';echo '<td>'.wp_kses_post($this->eventDetails($r,$event)).'</td></tr>';}echo '</tbody></table></div>';$this->pages($page,count($events),30,'transfer_history_page',['transfer_id'=>$id]);
    }
    private function eventDetails(array $transfer,array $event):string
    {
        $details=json_decode($event['details'],true,512,JSON_THROW_ON_ERROR);$parts=[];
        $quantities=$details['quantities']??[];
        if(in_array($event['operation'],['draft','depart'],true))foreach(($details['lines']??$transfer['lines'])as$pid=>$line)$quantities[$pid]=$line['quantity'];
        if($event['operation']==='putaway')$quantities=[$details['product']=>$details['quantity']];
        foreach($quantities as$pid=>$quantity)$parts[]=esc_html(($transfer['lines'][$pid]['label']??('#'.$pid)).' · #'.$pid.' × '.$quantity);
        if(isset($details['location'])){
            $t=$this->db->table('locations');$bin=$this->db->rows("SELECT b.code,r.code AS room_code FROM `$t` b JOIN `$t` r ON r.id=b.parent_id WHERE b.id=%d",[$details['location']])[0]??null;
            $parts[]=esc_html($bin?$bin['room_code'].' / '.$bin['code']:'#'.$details['location']);
        }
        return implode('<br>',$parts);
    }
    private function operation(array $r,string $op,string $label,string $explanation):void
    {
        echo '<section class="nalichno-replenishment-card"><h3>'.esc_html($label).'</h3><p>'.esc_html($explanation).'</p>';$this->start($op,['transfer_id'=>$r['id'],'version'=>$r['version']]);
        if(in_array($op,['arrive','putaway'],true)){
            echo '<label>'.esc_html__('Exact item','nalichno-inventory').'<select name="product_id" required>';
            foreach($r['lines']as$pid=>$l){$remaining=$op==='arrive'?$l['quantity']-$l['received']:$l['received']-$l['putaway'];if($remaining>0)echo '<option value="'.esc_attr((string)$pid).'">'.esc_html($l['label'].' · #'.$pid.' ('.$remaining.')').'</option>';}
            echo '</select></label><label>'.esc_html__('Units','nalichno-inventory').'<input type="number" name="quantity" min="1" max="1000000000" step="1" required></label>';
        }
        if($op==='putaway'){
            echo '<label>'.esc_html__('Room / bin','nalichno-inventory').'<select name="location" required><option value="">—</option>';
            $t=$this->db->table('locations');foreach($this->db->rows("SELECT b.id,b.code,r.code AS room_code FROM `$t` b JOIN `$t` r ON r.id=b.parent_id AND r.kind='room' AND r.active=1 WHERE b.kind='bin' AND b.active=1 ORDER BY r.code,b.code")as$b)echo '<option value="'.esc_attr($b['id']).'">'.esc_html($b['room_code'].' / '.$b['code']).'</option>';echo '</select></label>';
        }
        $this->finish($label);echo '</section>';
    }
    private function pages(int $page,int $count,int $limit,string $key,array $args):void
    {
        echo '<p>';if($page>1)echo '<a class="button" href="'.esc_url(self::url($args+[$key=>$page-1])).'">'.esc_html__('Previous page','nalichno-inventory').'</a> ';if($count===$limit)echo '<a class="button" href="'.esc_url(self::url($args+[$key=>$page+1])).'">'.esc_html__('Next page','nalichno-inventory').'</a>';echo '</p>';
    }
    private static function number(string $name):int {return Stock::quantity(Request::post($name));}
    public function action():void
    {
        if(!Request::isPost()||!current_user_can(Permissions::MANAGE))wp_die(esc_html__('You do not have permission to change inventory.','nalichno-inventory'),'', ['response'=>403]);
        check_admin_referer('nalichno_transfer');$id=0;$notice='saved';
        try{
            $op=Request::post('operation');$svc=new Transfers($this->db,new Commands($this->db));$actor=get_current_user_id();$ref=Request::post('reference');$key=Request::post('key');
            if($op==='setup'){if(!current_user_can('manage_options'))throw new StorageException('transfer_permission_denied');(new ReplenishmentSchema($this->db))->install();$notice='setup';}
            else{
                if(Request::post('confirmed')!=='1')throw new StorageException('transfer_confirmation_required');
                if($op==='draft'){
                    $lines=preg_split('/\R/',Request::textarea('lines'));if(count($lines)>100)throw new StorageException('invalid_transfer_lines');$items=[];
                    foreach($lines as$line){if(!preg_match('/^([1-9][0-9]{0,9}):([1-9][0-9]{0,9})$/D',trim($line),$m)||isset($items[(int)$m[1]]))throw new StorageException('invalid_transfer_lines');$items[Stock::quantity($m[1])]=Stock::quantity($m[2]);}
                    $id=$svc->draft(self::number('warehouse'),$items,$ref,$key,$actor)['id'];
                }else{
                    $id=self::number('transfer_id');$version=self::number('version');
                    match($op){
                        'depart'=>$svc->depart($id,$version,$ref,$key,$actor),
                        'arrive'=>$svc->arrive($id,$version,[self::number('product_id')=>self::number('quantity')],$ref,$key,$actor),
                        'putaway'=>$svc->putaway($id,$version,self::number('product_id'),self::number('location'),self::number('quantity'),$ref,$key,$actor),
                        'cancel','exception'=>$svc->flag($id,$version,$op==='cancel',$ref,$key,$actor),
                        default=>throw new StorageException('invalid_transfer_operation'),
                    };
                }
            }
        }catch(Throwable $e){$notice=$e instanceof StorageException?$e->getMessage():'transfer_failed';}
        wp_safe_redirect(self::url(array_filter(['transfer_id'=>$id,'transfer_notice'=>$notice])));exit;
    }
}
