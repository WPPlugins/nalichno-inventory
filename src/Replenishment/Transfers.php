<?php

declare(strict_types=1);
namespace OctavaWMS\WooCommerceInventory\Replenishment;

use OctavaWMS\WooCommerceInventory\Permissions;
use OctavaWMS\WooCommerceInventory\External\ExternalStock;
use OctavaWMS\WooCommerceInventory\Import\Imports;
use OctavaWMS\WooCommerceInventory\Storage\{Commands,Database,Stock,StorageException};
use OctavaWMS\WooCommerceInventory\Workflow\Projection;

/** One durable command owns each movement; no nested public stock commands. */
final class Transfers
{
    public function __construct(private readonly Database $db,private readonly Commands $commands) {}
    private function allowed(int $actor):void
    {
        if($actor!==get_current_user_id()||!current_user_can(Permissions::MANAGE))throw new StorageException('transfer_permission_denied');
        if((int)get_option(ReplenishmentSchema::OPTION)!==1)throw new StorageException('transfer_setup_required');
        (new ReplenishmentSchema($this->db))->verify();
    }
    private function item(int $id):\WC_Product
    {
        if(!current_user_can('edit_post',$id))throw new StorageException('transfer_permission_denied');
        return (new ExternalStock($this->db,$this->commands))->eligible($id);
    }
    private static function reference(string $value):string
    {
        $value=trim($value);
        if($value===''||!preg_match('//u',$value)||preg_match_all('/./us',$value)>191||preg_match('/[\x00-\x1f\x7f]/',$value))throw new StorageException('invalid_transfer_reference');
        return $value;
    }
    public function get(int $id,bool $lock=false):array
    {
        $r=$this->db->rows('SELECT * FROM `'.$this->db->table('transfers').'` WHERE id=%d'.($lock?' FOR UPDATE':''),[$id])[0]??null;
        if(!$r)throw new StorageException('transfer_missing');
        $r['lines']=json_decode($r['items'],true,512,JSON_THROW_ON_ERROR);return $r;
    }
    public function listing(int $page=1,string $state=''):array
    {
        return $this->db->rows('SELECT id,warehouse_id,state,reference,version,created_at FROM `'.$this->db->table('transfers').'`'.($state!==''?' WHERE state=%s':'').' ORDER BY id DESC LIMIT 20 OFFSET %d',$state!==''?[$state,(max(1,min(100000,$page))-1)*20]:[(max(1,min(100000,$page))-1)*20]);
    }
    public function history(int $id,int $page=1):array {return $this->db->rows('SELECT * FROM `'.$this->db->table('transfer_events').'` WHERE transfer_id=%d ORDER BY id DESC LIMIT 30 OFFSET %d',[$id,(max(1,min(100000,$page))-1)*30]);}
    private function event(int $id,string $command,string $op,int $actor,string $ref,array $details):void
    {
        if($this->db->scalar('SELECT id FROM `'.$this->db->table('transfer_events').'` WHERE transfer_id=%d AND reference=%s',[$id,$ref])!==null)throw new StorageException('transfer_reference_used');
        $this->db->execute('INSERT INTO `'.$this->db->table('transfer_events').'` (transfer_id,command_key,reference,operation,actor_id,details,created_at) VALUES (%d,%s,%s,%s,%d,%s,%s)',[$id,$command,$ref,$op,$actor,json_encode($details,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);
    }
    private function save(array $r):void
    {
        $this->db->execute('UPDATE `'.$this->db->table('transfers').'` SET state=%s,items=%s,version=version+1,updated_at=%s WHERE id=%d',[$r['state'],json_encode($r['lines'],JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s'),$r['id']]);
    }
    public function draft(int $warehouse,array $quantities,string $reference,string $key,int $actor):array
    {
        $this->allowed($actor);$reference=self::reference($reference);
        if(!$quantities||count($quantities)>100)throw new StorageException('invalid_transfer_lines');
        ksort($quantities,SORT_NUMERIC);
        return $this->commands->run($key,$actor,'transfer.draft',compact('warehouse','quantities','reference'),function($command)use($warehouse,$quantities,$reference,$actor){
            $w=(new ExternalStock($this->db,$this->commands))->warehouse($warehouse,true);
            if(!(int)$w['active'])throw new StorageException('external_warehouse_inactive');
            $lines=[];foreach($quantities as$id=>$q){if(!is_int($id)||$id<1||!is_int($q))throw new StorageException('invalid_quantity');Stock::quantity((string)$q);$p=$this->item((int)$id);$lines[$id]=['quantity'=>$q,'received'=>0,'putaway'=>0,'identity'=>Imports::identity($p),'label'=>$p->get_name()];}
            $now=gmdate('Y-m-d H:i:s');$this->db->execute('INSERT INTO `'.$this->db->table('transfers').'` (warehouse_id,items,reference,actor_id,created_at,updated_at) VALUES (%d,%s,%s,%d,%s,%s)',[$warehouse,json_encode($lines,JSON_THROW_ON_ERROR),$reference,$actor,$now,$now]);$id=(int)$this->db->scalar('SELECT LAST_INSERT_ID()');$this->event($id,$command,'draft',$actor,$reference,['lines'=>$lines]);return ['id'=>$id,'version'=>1];
        });
    }
    public function depart(int $id,int $version,string $reference,string $key,int $actor):array
    {
        $this->allowed($actor);$reference=self::reference($reference);
        $result=$this->commands->run($key,$actor,'transfer.depart',compact('id','version','reference'),function($command)use($id,$version,$reference,$actor){
            $r=$this->get($id,true);if((int)$r['version']!==$version||$r['state']!=='draft')throw new StorageException('stale_transfer');
            $svc=new ExternalStock($this->db,$this->commands);$w=$svc->warehouse((int)$r['warehouse_id'],true);if(!(int)$w['active'])throw new StorageException('external_warehouse_inactive');
            ksort($r['lines'],SORT_NUMERIC);foreach($r['lines']as$pid=>$line){$p=$this->item((int)$pid);if(!hash_equals($line['identity'],Imports::identity($p)))throw new StorageException('catalogue_changed');
                $table=$this->db->table('external_balances');$b=$this->db->rows("SELECT * FROM `$table` WHERE warehouse_id=%d AND product_id=%d FOR UPDATE",[$r['warehouse_id'],$pid])[0]??null;
                if(!$b||!hash_equals($b['identity'],$line['identity'])||(int)$b['quantity']<$line['quantity'])throw new StorageException('external_transfer_shortage');
                $next=(int)$b['quantity']-$line['quantity'];$this->db->execute("UPDATE `$table` SET quantity=%d,version=version+1,updated_at=%s WHERE warehouse_id=%d AND product_id=%d",[$next,gmdate('Y-m-d H:i:s'),$r['warehouse_id'],$pid]);
                $this->db->execute('INSERT INTO `'.$this->db->table('external_movements').'` (command_key,warehouse_id,product_id,actor_id,kind,quantity,before_quantity,after_quantity,reason,reference,details,created_at) VALUES (%s,%d,%d,%d,%s,%d,%d,%d,%s,%s,%s,%s)',[$command,$r['warehouse_id'],$pid,$actor,'transfer_depart',$line['quantity'],$b['quantity'],$next,'Verified transfer departure',$reference,json_encode(['transfer_id'=>$id],JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);
            }
            $this->db->execute('UPDATE `'.$this->db->table('transfers').'` SET departed_at=%s WHERE id=%d',[gmdate('Y-m-d H:i:s'),$id]);$r['state']='in_transit';$this->save($r);$this->event($id,$command,'depart',$actor,$reference,[]);return ['id'=>$id,'version'=>$version+1,'state'=>'in_transit','products'=>array_keys($r['lines'])];
        });
        foreach($result['products']as$pid){clean_post_cache($pid);wc_delete_product_transients($pid);}return $result;
    }
    public function arrive(int $id,int $version,array $quantities,string $reference,string $key,int $actor):array
    {
        $this->allowed($actor);$reference=self::reference($reference);if(!$quantities||count($quantities)>100)throw new StorageException('invalid_transfer_lines');ksort($quantities,SORT_NUMERIC);
        $result=$this->commands->run($key,$actor,'transfer.arrive',compact('id','version','quantities','reference'),function($command)use($id,$version,$quantities,$reference,$actor){
            $r=$this->get($id,true);if((int)$r['version']!==$version||!in_array($r['state'],['in_transit','partial'],true))throw new StorageException('stale_transfer');
            $projection=new Projection($this->db);$enrolled=[];
            foreach($quantities as$pid=>$q){if(!is_int($pid)||$pid<1||!is_int($q))throw new StorageException('invalid_quantity');Stock::quantity((string)$q);$line=$r['lines'][$pid]??null;$p=$this->item((int)$pid);
                if(!$line||!hash_equals($line['identity'],Imports::identity($p)))throw new StorageException('catalogue_changed');if($q>$line['quantity']-$line['received'])throw new StorageException('transfer_over_receipt');
                $t=$this->db->table('balances');$b=$this->db->rows("SELECT * FROM `$t` WHERE product_id=%d FOR UPDATE",[$pid])[0]??null;
                if(!$b){$this->db->execute("INSERT INTO `$t` (product_id,physical,updated_at) VALUES (%d,0,%s)",[$pid,gmdate('Y-m-d H:i:s')]);$b=['physical'=>0,'held'=>0,'reserved'=>0];}
                $positions=$this->db->rows('SELECT location_id,quantity FROM `'.$this->db->table('positions').'` WHERE product_id=%d FOR UPDATE',[$pid]);
                $reservations=$this->db->rows('SELECT quantity FROM `'.$this->db->table('reservations').'` WHERE product_id=%d FOR UPDATE',[$pid]);
                $unallocated=0;foreach($positions as$position)if((int)$position['location_id']===0)$unallocated=(int)$position['quantity'];
                if((int)array_sum(array_column($positions,'quantity'))!==(int)$b['physical']||(int)array_sum(array_column($reservations,'quantity'))!==(int)$b['reserved']||(int)$b['held']>$unallocated||(int)$b['physical']<(int)$b['held']+(int)$b['reserved'])throw new StorageException('stock_mismatch');
                $next=(int)$b['physical']+$q;Stock::quantity((string)$next,true);
                $this->db->execute('INSERT INTO `'.$this->db->table('positions').'` (product_id,location_id,quantity) VALUES (%d,0,%d) ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity),version=version+1',[$pid,$q]);
                $this->db->execute("UPDATE `$t` SET physical=%d,version=version+1,updated_at=%s WHERE product_id=%d",[$next,gmdate('Y-m-d H:i:s'),$pid]);
                $this->db->execute('INSERT INTO `'.$this->db->table('movements').'` (command_key,product_id,actor_id,kind,reason,reference,details,created_at) VALUES (%s,%d,%d,%s,%s,%s,%s,%s)',[$command,$pid,$actor,'transfer_arrive','Verified transfer arrival',$reference,json_encode(['transfer_id'=>$id,'quantity'=>$q,'to'=>0,'physical_before'=>(int)$b['physical'],'physical_after'=>$next],JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);
                $this->db->execute('INSERT INTO `'.$this->db->table('transfer_unallocated').'` (transfer_id,product_id,quantity) VALUES (%d,%d,%d) ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity)',[$id,$pid,$q]);
                $r['lines'][$pid]['received']+=$q;if($projection->enabled((int)$pid,true)){$projection->lock((int)$pid);$projection->publish((int)$pid);$enrolled[]=(int)$pid;}
            }
            $complete=true;foreach($r['lines']as$l)if($l['received']!==$l['quantity'])$complete=false;$r['state']=$complete?'awaiting_putaway':'partial';$this->save($r);$this->event($id,$command,'arrive',$actor,$reference,['quantities'=>$quantities]);return ['id'=>$id,'version'=>$version+1,'state'=>$r['state'],'enrolled'=>$enrolled];
        });
        (new Projection($this->db))->refresh($result['enrolled']);return $result;
    }
    public function putaway(int $id,int $version,int $product,int $location,int $quantity,string $reference,string $key,int $actor):array
    {
        $this->allowed($actor);$reference=self::reference($reference);Stock::quantity((string)$quantity);
        if($product<1||$location<1)throw new StorageException('invalid_transfer');
        $result=$this->commands->run($key,$actor,'transfer.putaway',compact('id','version','product','location','quantity','reference'),function($command)use($id,$version,$product,$location,$quantity,$reference,$actor){
            $r=$this->get($id,true);
            if((int)$r['version']!==$version||!in_array($r['state'],['partial','awaiting_putaway'],true))throw new StorageException('stale_transfer');
            $line=$r['lines'][$product]??null;$p=$this->item($product);
            if(!$line||!hash_equals($line['identity'],Imports::identity($p)))throw new StorageException('catalogue_changed');
            if($quantity>$line['received']-$line['putaway'])throw new StorageException('transfer_over_putaway');
            $b=$this->db->rows('SELECT * FROM `'.$this->db->table('balances').'` WHERE product_id=%d FOR UPDATE',[$product])[0]??null;
            if(!$b)throw new StorageException('stock_mismatch');
            $earmark=$this->db->scalar('SELECT quantity FROM `'.$this->db->table('transfer_unallocated').'` WHERE transfer_id=%d AND product_id=%d FOR UPDATE',[$id,$product]);
            if((int)$earmark!==$line['received']-$line['putaway'])throw new StorageException('stock_mismatch');
            $this->db->execute('UPDATE `'.$this->db->table('transfer_unallocated').'` SET quantity=quantity-%d WHERE transfer_id=%d AND product_id=%d',[$quantity,$id,$product]);
            $enrolled=(new Projection($this->db))->enabled($product,true);
            $allocator=$enrolled?new \OctavaWMS\WooCommerceInventory\Workflow\Orders($this->db,$this->commands):new Stock($this->db,$this->commands);
            $allocator->transferRows($product,0,$location,$quantity,(int)$b['version'],'Replenishment putaway: '.$id,$command,$actor);
            $r['lines'][$product]['putaway']+=$quantity;
            $complete=true;foreach($r['lines']as$l)if($l['putaway']!==$l['quantity'])$complete=false;
            if($complete)$r['state']='completed';
            $this->save($r);$this->event($id,$command,'putaway',$actor,$reference,compact('product','location','quantity'));
            return ['id'=>$id,'version'=>$version+1,'state'=>$r['state'],'enrolled'=>$enrolled?[$product]:[]];
        });
        (new Projection($this->db))->refresh($result['enrolled']);return $result;
    }

    /** Exceptions never restore quantities; only untouched drafts can be cancelled. */
    public function flag(int $id,int $version,bool $cancel,string $reference,string $key,int $actor):array
    {
        $this->allowed($actor);$reference=self::reference($reference);
        return $this->commands->run($key,$actor,'transfer.flag',compact('id','version','cancel','reference'),function($command)use($id,$version,$cancel,$reference,$actor){$r=$this->get($id,true);if((int)$r['version']!==$version||in_array($r['state'],['cancelled','completed'],true))throw new StorageException('stale_transfer');if($cancel&&$r['state']!=='draft')throw new StorageException('transfer_already_departed');$r['state']=$cancel?'cancelled':'exception';$this->save($r);$this->event($id,$command,$cancel?'cancel':'exception',$actor,$reference,[]);return ['id'=>$id,'version'=>$version+1,'state'=>$r['state']];});
    }
}
