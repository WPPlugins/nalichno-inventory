<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\External;

use OctavaWMS\WooCommerceInventory\{Catalogue, Permissions};
use OctavaWMS\WooCommerceInventory\Import\Imports;
use OctavaWMS\WooCommerceInventory\Storage\{Commands, Database, Stock, StorageException};

/** Quantity-only External warehouses. Never writes local balances, bins or Woo stock. */
final class ExternalStock
{
    public function __construct(private readonly Database $db, private readonly Commands $commands)
    {
    }

    private function allowed(int $actor): void
    {
        if ($actor!==get_current_user_id() || !current_user_can(Permissions::MANAGE)) {
            throw new StorageException('external_permission_denied');
        }
        if (!ExternalSchema::configured()) {
            throw new StorageException('external_storage_needs_setup');
        }
        (new ExternalSchema($this->db))->verify();
    }

    public function warehouses(): array
    {
        return $this->db->rows('SELECT * FROM `' . $this->db->table('external_warehouses') . '` ORDER BY active DESC,name,id');
    }

    public function warehouse(int $id, bool $lock = false): array
    {
        $w = $this->db->rows('SELECT * FROM `' . $this->db->table('external_warehouses') . '` WHERE id=%d' . ($lock?' FOR UPDATE':''), [$id])[0] ?? null;
        if (!$w || $w['kind']!=='external') {
            throw new StorageException('external_warehouse_missing');
        }
        return $w;
    }

    public function items(int $id): array
    {
        return $this->db->rows('SELECT b.*,w.code,w.name,w.active,w.public_enabled,w.lead_min,w.lead_max FROM `' . $this->db->table('external_balances') . '` b JOIN `' . $this->db->table('external_warehouses') . '` w ON w.id=b.warehouse_id WHERE b.product_id=%d ORDER BY w.name,w.id', [$id]);
    }

    public function history(int $warehouse, int $product = 0, int $page = 1): array
    {
        return $this->db->rows('SELECT * FROM `' . $this->db->table('external_movements') . '` WHERE warehouse_id=%d' . ($product?' AND product_id=%d':'') . ' ORDER BY id DESC LIMIT 20 OFFSET %d', $product?[$warehouse,$product,(max(1,$page)-1)*20]:[$warehouse,(max(1,$page)-1)*20]);
    }

    private static function text(string $s, int $max): string
    {
        $s=trim($s);
        if ($s==='' || !preg_match('//u',$s) || (function_exists('mb_strlen')?mb_strlen($s):preg_match_all('/./us',$s))>$max || preg_match('/[\x00-\x1F\x7F]/u',$s)) {
            throw new StorageException('invalid_external_details');
        }
        return $s;
    }

    private static function lead(int $min, int $max): void
    {
        if ($min<1 || $max<$min || $max>365) {
            throw new StorageException('invalid_external_lead_time');
        }
    }

    private function event(string $key,int $warehouse,int $product,int $actor,string $kind,int $quantity,int $before,int $after,string $reason,string $reference,array $details): void
    {
        $this->db->execute('INSERT INTO `' . $this->db->table('external_movements') . '` (command_key,warehouse_id,product_id,actor_id,kind,quantity,before_quantity,after_quantity,reason,reference,details,created_at) VALUES (%s,%d,%d,%d,%s,%d,%d,%d,%s,%s,%s,%s)',[$key,$warehouse,$product,$actor,$kind,$quantity,$before,$after,$reason,$reference,json_encode($details,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s')]);
    }

    public function create(string $code,string $name,int $min,int $max,bool $public,string $key,int $actor): array
    {
        $this->allowed($actor);$code=self::text($code,64);$name=self::text($name,160);self::lead($min,$max);
        return $this->commands->run($key,$actor,'external.create',compact('code','name','min','max','public'),function(string $command)use($code,$name,$min,$max,$public,$actor):array{
            $t=$this->db->table('external_warehouses');
            if ($this->db->rows("SELECT id FROM `$t` WHERE code=%s FOR UPDATE",[$code])) {
                throw new StorageException('external_code_exists');
            }
            $now=gmdate('Y-m-d H:i:s');
            $this->db->execute("INSERT INTO `$t` (code,name,kind,active,public_enabled,lead_min,lead_max,created_at,updated_at) VALUES (%s,%s,'external',1,%d,%d,%d,%s,%s)",[$code,$name,(int)$public,$min,$max,$now,$now]);
            $id=(int)$this->db->scalar('SELECT LAST_INSERT_ID()');
            $this->event($command,$id,0,$actor,'create',0,0,0,'External warehouse created','',compact('code','name','min','max','public'));
            return ['warehouse_id'=>$id,'version'=>1];
        });
    }

    public function configure(int $id,int $version,string $name,int $min,int $max,bool $active,bool $public,string $reason,string $key,int $actor): array
    {
        $this->allowed($actor);$name=self::text($name,160);$reason=self::text($reason,255);self::lead($min,$max);
        return $this->commands->run($key,$actor,'external.configure',compact('id','version','name','min','max','active','public','reason'),function(string $command)use($id,$version,$name,$min,$max,$active,$public,$reason,$actor):array{
            $before=$this->warehouse($id,true);
            if ((int)$before['version']!==$version) {
                throw new StorageException('stale_external_warehouse');
            }
            $this->db->execute('UPDATE `' . $this->db->table('external_warehouses') . '` SET name=%s,lead_min=%d,lead_max=%d,active=%d,public_enabled=%d,version=version+1,updated_at=%s WHERE id=%d',[$name,$min,$max,(int)$active,(int)$public,gmdate('Y-m-d H:i:s'),$id]);
            $this->event($command,$id,0,$actor,'configure',0,0,0,$reason,'',['before'=>$before,'after'=>compact('name','min','max','active','public')]);
            return ['warehouse_id'=>$id,'version'=>$version+1];
        });
    }

    public function eligible(int $id): \WC_Product
    {
        $p=Catalogue::product($id);
        if ($p->get_meta('_nalichno_identity_pending')==='yes' || $p->get_meta('_nalichno_condition_group')==='damaged') {
            throw new StorageException('product_identity_or_condition_pending');
        }
        $imports=$this->db->rows('SELECT review FROM `' . $this->db->table('imports') . '` WHERE status IN (\'review\',\'partial\') LIMIT 1001');
        if (count($imports)>1000) {
            throw new StorageException('import_review_required');
        }
        foreach($imports as $row) {
            $r=json_decode($row['review'],true,512,JSON_THROW_ON_ERROR);
            foreach($r['decisions'] as $d) {
                if($d['state']==='pending' && ((int)$d['product_id']===$id || in_array($id,$d['candidates'],true))) {
                    throw new StorageException('import_review_required');
                }
            }
        }
        return $p;
    }

    /** Shares the storefront's identity and publication requirements with checkout. */
    public function publicItems(int $id, int $warehouse = 0, bool $lock = false): array
    {
        if (!ExternalSchema::configured()) {
            return [];
        }
        $product = $this->eligible($id);
        if ($product->get_status() !== 'publish' || ($product->is_type('variation')
            && wc_get_product($product->get_parent_id())?->get_status() !== 'publish')) {
            return [];
        }
        $identity = Imports::identity($product);
        $balances = $this->db->table('external_balances');
        $warehouses = $this->db->table('external_warehouses');
        $where = $warehouse ? ' AND b.warehouse_id=%d' : '';
        $args = [$id, $identity];
        if ($warehouse) {
            $args[] = $warehouse;
        }
        return $this->db->rows(
            "SELECT b.*,w.code,w.lead_min,w.lead_max FROM `$balances` b JOIN `$warehouses` w ON w.id=b.warehouse_id
             WHERE b.product_id=%d AND b.identity=%s AND b.quantity>0
             AND w.kind='external' AND w.active=1 AND w.public_enabled=1$where
             ORDER BY w.lead_min,w.lead_max,w.id" . ($lock ? ' FOR UPDATE' : ''),
            $args
        );
    }

    public static function transferSource(array $row): array
    {
        return [
            'warehouse_id' => (int) $row['warehouse_id'],
            'code' => $row['code'],
            'identity' => $row['identity'],
            'lead_min' => (int) $row['lead_min'],
            'lead_max' => (int) $row['lead_max'],
        ];
    }

    public static function leadTime(array $source): string
    {
        // translators: 1: minimum working days; 2: maximum working days.
        return sprintf(__('%1$d–%2$d working days', 'nalichno-inventory'), $source['lead_min'], $source['lead_max']);
    }

    public function sellForCheckout(int $order, int $id, array $source, int $quantity, string $command): void
    {
        $this->commands->assertRunning();
        Stock::quantity((string) $quantity);
        $warehouse = $source['warehouse_id'];
        $this->warehouse($warehouse, true);
        $row = $this->publicItems($id, $warehouse, true)[0] ?? null;
        if (!$row || self::transferSource($row) !== $source || (int) $row['quantity'] < $quantity) {
            throw new StorageException('external_checkout_shortage');
        }

        $before = (int) $row['quantity'];
        $after = $before - $quantity;
        $table = $this->db->table('external_balances');
        $this->db->execute(
            "UPDATE `$table` SET quantity=%d,version=version+1,updated_at=%s WHERE warehouse_id=%d AND product_id=%d",
            [$after, gmdate('Y-m-d H:i:s'), $warehouse, $id]
        );
        $this->event($command, $warehouse, $id, 0, 'checkout_sale', $quantity, $before, $after, 'External transfer order', 'order:' . $order, $source);
    }

    public function receive(int $warehouse,int $id,int $version,int $quantity,string $reason,string $reference,string $identity,string $key,int $actor): array
    {
        return $this->change($warehouse,$id,$version,$quantity,$reason,$reference,$identity,$key,$actor,false);
    }

    public function count(int $warehouse,int $id,int $version,int $quantity,string $reason,string $reference,string $identity,string $key,int $actor): array
    {
        return $this->change($warehouse,$id,$version,$quantity,$reason,$reference,$identity,$key,$actor,true);
    }

    private function change(int $warehouse,int $id,int $version,int $quantity,string $reason,string $reference,string $identity,string $key,int $actor,bool $count): array
    {
        $this->allowed($actor);Stock::quantity((string)$quantity,$count);$reason=self::text($reason,255);$reference=self::text($reference,191);
        $result=$this->commands->run($key,$actor,$count?'external.count':'external.receive',compact('warehouse','id','version','quantity','reason','reference','identity'),function(string $command)use($warehouse,$id,$version,$quantity,$reason,$reference,$identity,$actor,$count):array{
            if (!current_user_can('edit_post',$id)) { throw new StorageException('external_permission_denied'); }
            $w=$this->warehouse($warehouse,true);
            if (!(int)$w['active']) {
                throw new StorageException('external_warehouse_inactive');
            }
            if (!hash_equals(Imports::identity($this->eligible($id)),$identity)) {
                throw new StorageException('catalogue_changed');
            }
            $t=$this->db->table('external_balances');$b=$this->db->rows("SELECT * FROM `$t` WHERE warehouse_id=%d AND product_id=%d FOR UPDATE",[$warehouse,$id])[0]??null;
            $previous=$b?(int)$b['quantity']:0;
            if ($b && !$count && !hash_equals($b['identity'],$identity)) { throw new StorageException('external_identity_review_required'); }
            if (($b?(int)$b['version']:0)!==$version) {
                throw new StorageException('stale_external_stock');
            }
            $next=$count?$quantity:$previous+$quantity;Stock::quantity((string)$next,true);
            if($b){$this->db->execute("UPDATE `$t` SET quantity=%d,identity=%s,version=version+1,updated_at=%s WHERE warehouse_id=%d AND product_id=%d",[$next,$identity,gmdate('Y-m-d H:i:s'),$warehouse,$id]);}
            else{$this->db->execute("INSERT INTO `$t` (warehouse_id,product_id,quantity,identity,updated_at) VALUES (%d,%d,%d,%s,%s)",[$warehouse,$id,$quantity,$identity,gmdate('Y-m-d H:i:s')]);}
            $this->event($command,$warehouse,$id,$actor,$count?'count':'receive',$quantity,$previous,$next,$reason,$reference,['identity'=>$identity]);
            return ['warehouse_id'=>$warehouse,'product_id'=>$id,'quantity'=>$next,'version'=>$version+1];
        });
        return $result;
    }
}
