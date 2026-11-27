<?php

declare(strict_types=1);
namespace OctavaWMS\WooCommerceInventory\Purchasing;

use OctavaWMS\WooCommerceInventory\{Catalogue,Permissions};
use OctavaWMS\WooCommerceInventory\External\ExternalStock;
use OctavaWMS\WooCommerceInventory\Import\Imports;
use OctavaWMS\WooCommerceInventory\Storage\{Commands,Database,Stock,StorageException};
use OctavaWMS\WooCommerceInventory\Workflow\{Orders,Projection};

final class Purchases
{
    public function __construct(private readonly Database $db,private readonly Commands $commands) {}
    private function ready():void
    {
        if(!current_user_can(Permissions::VIEW)&&!current_user_can(Permissions::MANAGE))throw new StorageException('purchase_permission_denied');
        if((int)get_option(\OctavaWMS\WooCommerceInventory\Storage\Schema::OPTION)!==\OctavaWMS\WooCommerceInventory\Storage\Schema::VERSION)throw new StorageException('schema_incomplete');
        if((int)get_option(PurchaseSchema::OPTION)!==PurchaseSchema::VERSION)throw new StorageException('purchase_setup_required');
        (new PurchaseSchema($this->db))->verify();
    }
    private function allowed(int $actor):void
    {
        if($actor!==get_current_user_id()||!current_user_can(Permissions::MANAGE))throw new StorageException('purchase_permission_denied');$this->ready();
    }
    public static function text(string $value,int $max=191,bool $required=false):string
    {
        $value=trim($value);if(($required&&$value==='')||!preg_match('//u',$value)||preg_match_all('/./us',$value)>$max||preg_match('/[\x00-\x1f\x7f<>]/',$value))throw new StorageException('invalid_purchase_details');return $value;
    }
    private function item(int $id,bool $posting=false):\WC_Product
    {
        if(!current_user_can('edit_post',$id))throw new StorageException('purchase_permission_denied');
        return $posting?(new ExternalStock($this->db,$this->commands))->eligible($id):Catalogue::product($id);
    }
    public function get(int $id,bool $lock=false):array
    {
        $this->ready();$r=$this->db->rows('SELECT * FROM `'.$this->db->table('purchase_orders').'` WHERE id=%d'.($lock?' FOR UPDATE':''),[$id])[0]??null;
        if(!$r)throw new StorageException('purchase_missing');$r['lines']=json_decode($r['items'],true,512,JSON_THROW_ON_ERROR);return $r;
    }
    public function listing(string $query='',string $state='',string $from='',string $to='',int $page=1):array
    {
        $this->ready();$where=['1=1'];$args=[];$query=self::text($query,200);
        if($query!==''){$where[]='(CAST(id AS CHAR)=%s OR supplier LIKE %s OR reference LIKE %s OR items LIKE %s)';$q='%'.addcslashes($query,'\\%_').'%';array_push($args,preg_replace('/^PO-/i','',$query),$q,$q,$q);}
        if($state!==''){$where[]='state=%s';$args[]=$state;}
        foreach([[$from,'>=','00:00:00'],[$to,'<=','23:59:59']]as[$date,$op,$time])if($date!==''){self::date($date);$where[]="created_at $op %s";$args[]=$date.' '.$time;}
        $args[]=(max(1,min(100000,$page))-1)*20;
        $rows=$this->db->rows('SELECT * FROM `'.$this->db->table('purchase_orders').'` WHERE '.implode(' AND ',$where).' ORDER BY id DESC LIMIT 20 OFFSET %d',$args);
        foreach($rows as&$r)$r['lines']=json_decode($r['items'],true,512,JSON_THROW_ON_ERROR);return $rows;
    }
    public function history(int $id):array {$this->ready();return $this->db->rows('SELECT * FROM `'.$this->db->table('purchase_events').'` WHERE order_id=%d ORDER BY id',[$id]);}
    private static function date(string $value):void
    {
        if($value==='')return;$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);if(!$d||$d->format('Y-m-d')!==$value)throw new StorageException('invalid_purchase_details');
    }
    private function event(int $id,string $command,string $op,string $ref,int $actor,array $details):void
    {
        if($this->db->scalar('SELECT id FROM `'.$this->db->table('purchase_events').'` WHERE order_id=%d AND reference=%s',[$id,$ref])!==null)throw new StorageException('purchase_reference_used');
        $this->db->execute('INSERT INTO `'.$this->db->table('purchase_events').'` (order_id,command_key,operation,reference,actor_id,details,created_at) VALUES (%d,%s,%s,%s,%d,%s,%s)',[$id,$command,$op,$ref,$actor,json_encode($details,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);
    }
    private function save(array $r):void
    {
        $this->db->execute('UPDATE `'.$this->db->table('purchase_orders').'` SET state=%s,items=%s,version=version+1,updated_at=%s WHERE id=%d',[$r['state'],json_encode($r['lines'],JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s'),$r['id']]);
    }
    public function draft(int $id,int $version,string $type,array $quantities,array $meta,string $key,int $actor):array
    {
        $this->allowed($actor);if(!in_array($type,['planned','direct'],true)||!$quantities||count($quantities)>100)throw new StorageException('invalid_purchase_lines');
        $supplier=self::text($meta['supplier']??'',160);$reference=self::text($meta['reference']??'');$date=self::text($meta['expected_date']??'',10);self::date($date);$notes=self::text($meta['notes']??'',2000);ksort($quantities,SORT_NUMERIC);
        return $this->commands->run($key,$actor,'purchase.draft',compact('id','version','type','quantities','supplier','reference','date','notes'),function($command)use($id,$version,$type,$quantities,$supplier,$reference,$date,$notes,$actor){
            if($id){$r=$this->get($id,true);if((int)$r['version']!==$version||$r['state']!=='draft'||$r['type']!==$type)throw new StorageException('stale_purchase');}
            elseif($version!==0)throw new StorageException('stale_purchase');
            $lines=[];foreach($quantities as$pid=>$q){if(!is_int($pid)||$pid<1||!is_int($q))throw new StorageException('invalid_purchase_lines');Stock::quantity((string)$q,$type==='direct');$p=$this->item($pid);$lines[$pid]=['expected'=>$type==='planned'?$q:null,'received'=>0,'allocated'=>0,'cancelled'=>0,'identity'=>Imports::identity($p),'label'=>Catalogue::label($p)];}
            $now=gmdate('Y-m-d H:i:s');
            if($id)$this->db->execute('UPDATE `'.$this->db->table('purchase_orders').'` SET supplier=%s,reference=%s,expected_date=%s,notes=%s,items=%s,version=version+1,updated_at=%s WHERE id=%d',[$supplier,$reference,$date,$notes,json_encode($lines,JSON_THROW_ON_ERROR),$now,$id]);
            else{$this->db->execute('INSERT INTO `'.$this->db->table('purchase_orders').'` (type,supplier,reference,expected_date,notes,items,actor_id,created_at,updated_at) VALUES (%s,%s,%s,%s,%s,%s,%d,%s,%s)',[$type,$supplier,$reference,$date,$notes,json_encode($lines,JSON_THROW_ON_ERROR),$actor,$now,$now]);$id=(int)$this->db->scalar('SELECT LAST_INSERT_ID()');}
            $this->event($id,$command,$version?'edit':'draft','@'.$command,$actor,compact('type','supplier','reference','date','notes','lines'));return ['id'=>$id,'version'=>$version+1];
        });
    }
    public function transition(int $id,int $version,string $op,string $reason,string $key,int $actor):array
    {
        $this->allowed($actor);$reason=self::text($reason,191,in_array($op,['stop','cancel'],true));
        return $this->commands->run($key,$actor,'purchase.'.$op,compact('id','version','op','reason'),function($command)use($id,$version,$op,$reason,$actor){
            $r=$this->get($id,true);if((int)$r['version']!==$version)throw new StorageException('stale_purchase');$received=array_sum(array_column($r['lines'],'received'));$allocated=array_sum(array_column($r['lines'],'allocated'));
            if($op==='confirm'&&$r['type']==='planned'&&$r['state']==='draft'){
                foreach($r['lines']as$pid=>$l)if(!hash_equals($l['identity'],Imports::identity($this->item($pid,true))))throw new StorageException('catalogue_changed');$r['state']='confirmed';
            }elseif($op==='cancel'&&in_array($r['state'],['draft','confirmed'],true)&&$received===0)$r['state']='cancelled';
            elseif($op==='stop'&&$r['type']==='planned'&&in_array($r['state'],['confirmed','partial'],true)&&$received>0){foreach($r['lines']as&$l)$l['cancelled']=$l['expected']-$l['received'];unset($l);$r['state']='received';}
            elseif($op==='close'&&$r['state']==='received'&&$received===$allocated)$r['state']='closed';
            else throw new StorageException('purchase_transition_blocked');
            $this->save($r);$this->event($id,$command,$op,'@'.$command,$actor,compact('reason'));return ['id'=>$id,'version'=>$version+1,'state'=>$r['state']];
        });
    }
    /** Shared strict input shape: product => {quantity, bins: [binId => units]}. */
    private function normalize(array $lines,bool $receipt):array
    {
        if(!$lines||count($lines)>100)throw new StorageException('invalid_purchase_lines');ksort($lines,SORT_NUMERIC);$out=[];
        foreach($lines as$pid=>$l){if(!is_int($pid)||$pid<1||!is_array($l)||!is_int($l['quantity']??null)||!is_array($l['bins']??null))throw new StorageException('invalid_purchase_lines');$q=$l['quantity'];Stock::quantity((string)$q);$bins=$l['bins'];if(count($bins)>100)throw new StorageException('invalid_purchase_lines');ksort($bins,SORT_NUMERIC);
            foreach($bins as$bin=>$units){if(!is_int($bin)||$bin<1||!is_int($units))throw new StorageException('invalid_purchase_lines');Stock::quantity((string)$units);}
            if(array_sum($bins)>$q||(!$receipt&&array_sum($bins)!==$q))throw new StorageException('purchase_allocation_exceeds_receipt');$out[$pid]=['quantity'=>$q,'bins'=>$bins];
        }return $out;
    }
    private function validate(array $r,array $lines,bool $receipt):void
    {
        if($receipt?!(($r['type']==='direct'&&$r['state']==='draft')||($r['type']==='planned'&&in_array($r['state'],['confirmed','partial'],true))):!in_array($r['state'],['partial','received'],true))throw new StorageException('purchase_transition_blocked');
        foreach($lines as$pid=>$input){
            foreach($input['bins']as$bin=>$units){$t=$this->db->table('locations');$valid=$this->db->scalar("SELECT b.id FROM `$t` b JOIN `$t` r ON r.id=b.parent_id WHERE b.id=%d AND b.kind='bin' AND b.active=1 AND r.kind='room' AND r.active=1",[$bin]);if(!$valid)throw new StorageException('inactive_location');}
            $l=$r['lines'][$pid]??null;if(!$l||!hash_equals($l['identity'],Imports::identity($this->item($pid,true))))throw new StorageException('catalogue_changed');
            if($receipt&&$r['type']==='planned'&&$input['quantity']>$l['expected']-$l['received']-$l['cancelled'])throw new StorageException('purchase_over_receipt');
            if(!$receipt&&$input['quantity']>$l['received']-$l['allocated'])throw new StorageException('purchase_over_allocation');
        }
    }
    public function preview(int $id,int $version,array $lines,bool $receipt):array
    {
        $this->allowed(get_current_user_id());$r=$this->get($id);if((int)$r['version']!==$version)throw new StorageException('stale_purchase');$lines=$this->normalize($lines,$receipt);$this->validate($r,$lines,$receipt);return $lines;
    }
    private function allocateRows(array &$r,int $pid,array $bins,string $command,int $actor):void
    {
        foreach($bins as$bin=>$q){
            $pending=$this->db->scalar('SELECT quantity FROM `'.$this->db->table('purchase_unallocated').'` WHERE order_id=%d AND product_id=%d FOR UPDATE',[$r['id'],$pid]);
            if((int)$pending!==$r['lines'][$pid]['received']-$r['lines'][$pid]['allocated']||$q>(int)$pending)throw new StorageException('stock_mismatch');
            $this->db->execute('UPDATE `'.$this->db->table('purchase_unallocated').'` SET quantity=quantity-%d WHERE order_id=%d AND product_id=%d',[$q,$r['id'],$pid]);
            $b=$this->db->rows('SELECT version FROM `'.$this->db->table('balances').'` WHERE product_id=%d FOR UPDATE',[$pid])[0];
            $svc=(new Projection($this->db))->enabled($pid,true)?new Orders($this->db,$this->commands):new Stock($this->db,$this->commands);
            $svc->transferRows($pid,0,$bin,$q,(int)$b['version'],'Purchase putaway: '.$r['id'],$command,$actor);$r['lines'][$pid]['allocated']+=$q;
        }
    }
    public function post(int $id,int $version,array $lines,bool $receipt,string $reference,string $key,int $actor):array
    {
        $this->allowed($actor);$lines=$this->normalize($lines,$receipt);$reference=self::text($reference,191,true);if(str_starts_with($reference,'@'))throw new StorageException('invalid_purchase_details');
        $result=$this->commands->run($key,$actor,$receipt?'purchase.receive':'purchase.allocate',compact('id','version','lines','receipt','reference'),function($command)use($id,$version,$lines,$receipt,$reference,$actor){
            $r=$this->get($id,true);if((int)$r['version']!==$version)throw new StorageException('stale_purchase');$this->validate($r,$lines,$receipt);
            // Stable product order; acquire every balance before hierarchy or pending-allocation locks.
            foreach($lines as$pid=>$input){$t=$this->db->table('balances');if($receipt)$this->db->execute("INSERT INTO `$t` (product_id,physical,updated_at) VALUES (%d,0,%s) ON DUPLICATE KEY UPDATE product_id=product_id",[$pid,gmdate('Y-m-d H:i:s')]);$b=$this->db->rows("SELECT * FROM `$t` WHERE product_id=%d FOR UPDATE",[$pid])[0]??null;if(!$b)throw new StorageException('stock_mismatch');}
            $enrolled=[];$projection=new Projection($this->db);$stock=new Stock($this->db,$this->commands);
            foreach($lines as$pid=>$input){
                // Recheck holds and identity under the stock command before any posting.
                $this->item($pid,true);
                if($receipt){$stock->receiveRows($pid,$input['quantity'],'PO-'.$id.' / '.$reference,$command,$actor);$this->db->execute('INSERT INTO `'.$this->db->table('purchase_unallocated').'` (order_id,product_id,quantity) VALUES (%d,%d,%d) ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity)',[$id,$pid,$input['quantity']]);$r['lines'][$pid]['received']+=$input['quantity'];}
                $this->allocateRows($r,$pid,$input['bins'],$command,$actor);
                if($projection->enabled($pid,true)){$projection->lock($pid);$projection->publish($pid);$enrolled[]=$pid;}
            }
            if($receipt){$complete=$r['type']==='direct';if(!$complete){$complete=true;foreach($r['lines']as$l)if($l['received']+$l['cancelled']!==$l['expected'])$complete=false;}$r['state']=$complete?'received':'partial';}
            $this->save($r);$this->event($id,$command,$receipt?'receive':'allocate',$reference,$actor,['lines'=>$lines]);return ['id'=>$id,'version'=>$version+1,'state'=>$r['state'],'enrolled'=>$enrolled];
        });
        (new Projection($this->db))->refresh($result['enrolled']);return $result;
    }
    public static function totals(array $r):array
    {
        $expected=$received=$allocated=$outstanding=0;foreach($r['lines']as$l){$expected+=$l['expected']??0;$received+=$l['received'];$allocated+=$l['allocated'];$outstanding+=max(0,($l['expected']??0)-$l['received']-$l['cancelled']);}return compact('expected','received','allocated','outstanding')+['pending'=>$received-$allocated];
    }
}
