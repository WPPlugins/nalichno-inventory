<?php

declare(strict_types=1);
namespace OctavaWMS\WooCommerceInventory\Warehouse;

use OctavaWMS\WooCommerceInventory\Permissions;
use OctavaWMS\WooCommerceInventory\External\ExternalStock;
use OctavaWMS\WooCommerceInventory\Replenishment\Unallocated;
use OctavaWMS\WooCommerceInventory\Storage\{Commands,Database,Hierarchy,Schema,Stock,StorageException};
use OctavaWMS\WooCommerceInventory\Workflow\{Orders,Projection};

/** Product block commands allocate existing local units only. */
final class ProductAllocation
{
    public function __construct(private readonly Database $db,private readonly Commands $commands) {}

    private function allowed(int $product,bool $write=false):void
    {
        if(!current_user_can($write?Permissions::MANAGE:Permissions::VIEW)||!current_user_can('edit_post',$product))throw new StorageException('allocation_permission_denied');
        if((int)get_option(Schema::OPTION)!==Schema::VERSION)throw new StorageException('schema_incomplete');
        (new Schema($this->db))->verify();
    }

    /** A bounded authorized snapshot; large warehouses retain the extended view. */
    public function bins(bool $lock=false):array
    {
        $t=$this->db->table('locations');
        $rows=$this->db->rows("SELECT b.id,b.code,b.name,r.code AS room_code FROM `$t` b JOIN `$t` r ON r.id=b.parent_id WHERE b.kind='bin' AND b.active=1 AND r.kind='room' AND r.active=1 ORDER BY r.code,b.code,b.id LIMIT 201".($lock?' FOR UPDATE':''));
        if(count($rows)>200)throw new StorageException('allocation_use_extended');
        return array_map(static fn($b)=>['id'=>(int)$b['id'],'code'=>$b['code'],'name'=>$b['name'],'label'=>$b['room_code'].' / '.$b['code']],$rows);
    }

    public static function resolve(array $bins,string $text):int
    {
        if(preg_match('/[\x00-\x1f\x7f]/',$text))throw new StorageException('allocation_bin_unknown');
        $text=trim($text);if($text===''||strlen($text)>512)throw new StorageException('allocation_bin_unknown');
        $matches=array_filter($bins,static fn($b)=>$b['code']===$text||$b['label']===$text);
        if(count($matches)!==1)throw new StorageException(count($matches)>1?'allocation_bin_ambiguous':'allocation_bin_unknown');
        return (int)array_values($matches)[0]['id'];
    }

    private function free(array $stock,bool $enrolled):int
    {
        $unallocated=0;foreach($stock['positions']as$p)if($p['id']===0)$unallocated=$p['quantity'];
        if(!$stock['consistent']||(!$enrolled&&($stock['held']>0||$stock['reserved']>0)))return 0;
        $earmarked=Unallocated::outstanding($this->db,$stock['product_id']);
        $checkout=$enrolled?(new Projection($this->db))->held($stock['product_id']):0;
        return max(0,min($unallocated-$stock['held']-$earmarked,$stock['physical']-$stock['reserved']-$stock['held']-$checkout));
    }

    /** Active source bins retain picked units; unpicked reservations stay pickable after a bin move. */
    private function sources(array $stock,array $bins,bool $enrolled):array
    {
        if(!$stock['consistent']||(!$enrolled&&($stock['held']>0||$stock['reserved']>0)))return [];
        $sources=[];$free=$this->free($stock,$enrolled);
        if($free>0)$sources[]=['id'=>0,'label'=>__('Unallocated','nalichno-inventory'),'quantity'=>$free];
        $picked=[];foreach($this->db->rows('SELECT location_id,SUM(quantity) AS quantity FROM `'.$this->db->table('picks').'` WHERE product_id=%d GROUP BY location_id',[$stock['product_id']])as$p)$picked[(int)$p['location_id']]=(int)$p['quantity'];
        $active=array_column($bins,null,'id');
        foreach($stock['positions']as$p){
            if($p['id']<1||!$p['pickable']||!isset($active[$p['id']]))continue;
            $quantity=max(0,$p['quantity']-($picked[$p['id']]??0));
            if($quantity>0)$sources[]=['id'=>$p['id'],'label'=>$active[$p['id']]['label'],'quantity'=>$quantity];
        }
        return $sources;
    }

    public function snapshot(int $product):array
    {
        $this->allowed($product);$stock=(new Availability($this->db))->product($product);$bins=[];$sources=[];$reason='';$free=0;
        $enrolled=(new Projection($this->db))->enabled($product);
        try{(new ExternalStock($this->db,$this->commands))->eligible($product);$bins=$this->bins();if($stock){$free=$this->free($stock,$enrolled);$sources=$this->sources($stock,$bins,$enrolled);}}catch(StorageException $e){$reason=$e->getMessage();}
        return ['product_id'=>$product,'stock'=>$stock,'bins'=>$bins,'sources'=>$sources,'allocatable'=>$free,'reason'=>$reason,'enrolled'=>$enrolled];
    }

    /** Separate command contract: old Unallocated retries keep their original operation and payload. */
    public function reallocate(int $product,int $version,int $from,int $bin,string $text,int $quantity,string $key,int $actor):array
    {
        $this->allowed($product,true);if($actor!==get_current_user_id())throw new StorageException('allocation_permission_denied');
        Stock::quantity((string)$quantity);if($from<1)throw new StorageException('allocation_source_changed');
        $result=$this->commands->run($key,$actor,'product.bin_reallocate',compact('product','version','from','bin','text','quantity'),function($command)use($product,$version,$from,$bin,$text,$quantity,$actor){
            $balance=$this->db->rows('SELECT * FROM `'.$this->db->table('balances').'` WHERE product_id=%d FOR UPDATE',[$product])[0]??null;
            if(!$balance||(int)$balance['version']!==$version)throw new StorageException('stale_stock');
            (new ExternalStock($this->db,$this->commands))->eligible($product);
            (new Hierarchy($this->db))->lock();$bins=$this->bins(true);$resolved=self::resolve($bins,$text);
            if($bin<1||$bin!==$resolved)throw new StorageException('allocation_bin_changed');
            if($from===$resolved)throw new StorageException('allocation_same_bin');
            if(!in_array($from,array_column($bins,'id'),true))throw new StorageException('allocation_source_changed');
            $stock=(new Availability($this->db))->product($product);$projection=new Projection($this->db);$enrolled=$projection->enabled($product,true);
            $sources=$stock?array_column($this->sources($stock,$bins,$enrolled),null,'id'):[];
            if(!isset($sources[$from])||$quantity>$sources[$from]['quantity'])throw new StorageException('allocation_shortage');
            $allocator=$enrolled?new Orders($this->db,$this->commands):new Stock($this->db,$this->commands);
            $allocator->transferRows($product,$from,$resolved,$quantity,$version,'Product bin reallocation',$command,$actor);
            return ['product_id'=>$product,'version'=>$version+1,'quantity'=>$quantity,'source'=>$from,'destination'=>$resolved,'enrolled'=>$enrolled];
        });
        if($result['enrolled'])(new Projection($this->db))->refresh([$product]);
        return $result;
    }

    public function allocate(int $product,int $version,int $bin,string $text,int $quantity,string $key,int $actor):array
    {
        $this->allowed($product,true);if($actor!==get_current_user_id())throw new StorageException('allocation_permission_denied');Stock::quantity((string)$quantity);
        $result=$this->commands->run($key,$actor,'product.quick_allocate',compact('product','version','bin','text','quantity'),function($command)use($product,$version,$bin,$text,$quantity,$actor){
            $balance=$this->db->rows('SELECT * FROM `'.$this->db->table('balances').'` WHERE product_id=%d FOR UPDATE',[$product])[0]??null;
            if(!$balance||(int)$balance['version']!==$version)throw new StorageException('stale_stock');
            (new ExternalStock($this->db,$this->commands))->eligible($product);
            (new Hierarchy($this->db))->lock();$resolved=self::resolve($this->bins(true),$text);if($bin<1||$bin!==$resolved)throw new StorageException('allocation_bin_changed');
            $stock=(new Availability($this->db))->product($product);$projection=new Projection($this->db);$enrolled=$projection->enabled($product,true);
            if(!$stock||$quantity>$this->free($stock,$enrolled))throw new StorageException('allocation_shortage');
            $allocator=$enrolled?new Orders($this->db,$this->commands):new Stock($this->db,$this->commands);
            $allocator->transferRows($product,0,$resolved,$quantity,$version,'Product quick allocation',$command,$actor);
            return ['product_id'=>$product,'version'=>$version+1,'quantity'=>$quantity,'destination'=>$resolved,'enrolled'=>$enrolled];
        });
        if($result['enrolled'])(new Projection($this->db))->refresh([$product]);
        return $result;
    }
}
