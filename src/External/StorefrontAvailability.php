<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\External;

use OctavaWMS\WooCommerceInventory\Storage\{Commands, Database};
use OctavaWMS\WooCommerceInventory\Workflow\Projection;
use Throwable;

/** Public presentation shares external eligibility without exposing warehouse internals. */
final class StorefrontAvailability
{
    private bool $legacy = false;
    private mixed $previousShortcode = null;

    public function __construct(private readonly Database $db)
    {
    }

    public function register(): void
    {
        $this->legacy = $this->detachLegacyStockDisplay();
        add_filter('woocommerce_get_stock_html',[$this,'html'],PHP_INT_MAX,2);
        add_filter('woocommerce_get_availability_text',[$this,'text'],PHP_INT_MAX,2);
        add_filter('rest_post_dispatch',[$this,'response'],PHP_INT_MAX,3);
        add_filter('render_block_woocommerce/product-stock-indicator',[$this,'stockIndicator'],PHP_INT_MAX,3);
        add_action('woocommerce_after_shop_loop_item_title',[$this,'loop'],11);
        add_action('woocommerce_single_product_summary',[$this,'variableSummary'],25);
        add_action('wp_enqueue_scripts',[$this,'assets']);
        global $shortcode_tags;
        $this->previousShortcode=$shortcode_tags['nalichno_availability']??null;
        add_shortcode('nalichno_availability',[$this,'shortcode']);
    }

    /** Remove only the old adapter's three stock callbacks; leave its other site behavior intact. */
    public function detachLegacyStockDisplay(): bool
    {
        if(!defined('WPMU_PLUGIN_DIR'))return false;
        $file=realpath(WPMU_PLUGIN_DIR.'/ironlogic-storefront-stock.php');
        if(!$file)return false;
        global $wp_filter;$found=false;
        foreach(['woocommerce_get_availability_text','woocommerce_get_stock_html','woocommerce_after_shop_loop_item_title']as$hook){
            foreach(($wp_filter[$hook]->callbacks??[])as$priority=>$callbacks){
                foreach($callbacks as$callback){
                    $fn=$callback['function'];
                    if($fn instanceof \Closure && realpath((new \ReflectionFunction($fn))->getFileName()?:'')===$file){remove_filter($hook,$fn,$priority);$found=true;}
                }
            }
        }
        return $found;
    }

    public function sources(\WC_Product $product): array
    {
        if(!ExternalSchema::configured() || $product->get_status()!=='publish')return [];
        if($product->is_type('variation') && wc_get_product($product->get_parent_id())?->get_status()!=='publish')return [];
        if($product->is_type('variable')){
            $children=$product->get_children();if(count($children)>1000)return [];$sources=[];
            foreach($children as$id){$child=wc_get_product($id);if($child)$sources=array_merge($sources,$this->sources($child));}
            usort($sources,static fn($a,$b)=>[$a['lead_min'],$a['lead_max']]<=>[$b['lead_min'],$b['lead_max']]);return $sources;
        }
        try{
            $stock = new ExternalStock($this->db, new Commands($this->db));
            return array_map(static fn (array $row): array => [
                'lead_min' => (int) $row['lead_min'],
                'lead_max' => (int) $row['lead_max'],
            ], $stock->publicItems($product->get_id()));
        }catch(Throwable $e){return [];}
    }

    private function enrolled(int $id): bool
    {
        try{return (new Projection($this->db))->enabled($id);}catch(Throwable $e){return false;}
    }

    private function hasExternal(int $id): bool
    {
        if(!ExternalSchema::configured())return false;
        try{return (new ExternalStock($this->db,new Commands($this->db)))->items($id)!==[];}catch(Throwable $e){return false;}
    }

    private function scoped(\WC_Product $p): bool
    {
        return $this->legacy || $this->enrolled($p->get_id()) || $this->hasExternal($p->get_id()) || ($p->is_type('variable') && $this->sources($p)!==[]);
    }

    public function data(\WC_Product $p): array
    {
        $parent=$p->is_type('variation')?wc_get_product($p->get_parent_id()):null;
        if($p->get_status()!=='publish'||($p->is_type('variation')&&(!$parent||$parent->get_status()!=='publish'))){return ['local_available'=>false,'external_available'=>false,'lead_time'=>''];}
        $local=$this->enrolled($p->get_id())?(get_option('woocommerce_manage_stock')==='yes'&&(new Projection($this->db))->quantity($p->get_id())>0):$p->is_in_stock();
        $sources=$this->sources($p);$s=$sources[0]??null;
        return ['local_available'=>$local,'external_available'=>$s!==null,'lead_time'=>$s?ExternalStock::leadTime($s):''];
    }

    private function externalText(\WC_Product $p,string $lead): string
    {
        // translators: %s: the transfer lead time.
        return sprintf($p->is_type('variable')?__('Some options are available from external warehouse. Transfer: %s. Choose an option to confirm.','nalichno-inventory'):__('Available from external warehouse. Transfer: %s.','nalichno-inventory'),$lead);
    }

    public function text(string $text,\WC_Product $p): string
    {
        if(!$this->scoped($p))return $text;
        try{$data=$this->data($p);$local=$data['local_available']?__('In stock','nalichno-inventory'):__('Out of stock','nalichno-inventory');
            return $data['external_available']?$local.' · '.$this->externalText($p,$data['lead_time']):$local;
        }catch(Throwable $e){return __('Out of stock','nalichno-inventory');}
    }

    public function html(string $html,\WC_Product $p): string
    {
        if(!$this->scoped($p))return $html;
        try{$d=$this->data($p);$class=$d['local_available']?'in-stock':'out-of-stock';$label=$d['local_available']?__('In stock','nalichno-inventory'):__('Out of stock','nalichno-inventory');
            $out='<div class="nalichno-availability"><p class="stock '.$class.'">'.esc_html__('Our warehouse','nalichno-inventory').': '.esc_html($label).'</p>';
            if ($d['external_available']) {
                $out .= '<p class="nalichno-external-availability">' . esc_html($this->externalText($p, $d['lead_time'])) . '</p>';
                if (!$p->is_type('variable') && (!$this->enrolled($p->get_id()) || $d['local_available'] || get_option('woocommerce_manage_stock') !== 'yes')) {
                    $out .= '<small>' . esc_html__('External stock is not available for immediate checkout. Contact us to arrange a transfer.', 'nalichno-inventory') . '</small>';
                }
            }
            return $out.'</div>';
        }catch(Throwable $e){return '<p class="stock out-of-stock">'.esc_html__('Availability needs confirmation.','nalichno-inventory').'</p>';}
    }

    /** Woo's stock block can generate a numeric low-stock message after availability filters. */
    public function stockIndicator(string $content,array $parsed,\WP_Block $block): string
    {
        global $product;
        $p=isset($block->context['postId'])?wc_get_product((int)$block->context['postId']):$product;
        if(!$p instanceof \WC_Product || !$this->scoped($p))return $content;
        $availability=$this->html('', $p);
        // Retain the native wrapper and variation-interactivity attributes. Its
        // Store API text is also normalized by response(); no quantity is exposed.
        if(preg_match('/\A(\s*<div\b[^>]*>).*<\/div>\s*\z/s',$content,$m))return $m[1].$availability.'</div>';
        return $availability;
    }

    public function loop(): void
    {
        global $product;if($product instanceof \WC_Product && $this->scoped($product))echo wp_kses_post(wc_get_stock_html($product));
    }

    public function variableSummary(): void
    {
        global $product;
        if($product instanceof \WC_Product && $product->is_type('variable') && $this->sources($product)!==[])echo wp_kses_post($this->html('', $product));
    }

    public function shortcode(array|string $attributes=[]): string
    {
        global $product;$a=shortcode_atts(['product_id'=>0],is_array($attributes)?$attributes:[]);
        $p=(int)$a['product_id']>0?wc_get_product((int)$a['product_id']):$product;
        if(!$p instanceof \WC_Product||$p->get_status()!=='publish')return '';
        if($p->is_type('variation')&&wc_get_product($p->get_parent_id())?->get_status()!=='publish')return '';
        return $this->html('', $p);
    }

    public function response(mixed $response,mixed $server,\WP_REST_Request $request): mixed
    {
        if(!str_starts_with($request->get_route(),'/wc/store/')||!$response instanceof \WP_REST_Response)return $response;
        $walk=function(mixed $data)use(&$walk):mixed{
            if(!is_array($data))return $data;
            if(isset($data['id'])&&(isset($data['stock_availability'])||isset($data['is_purchasable']))){
                $p=wc_get_product((int)$data['id']);
                if($p && $this->scoped($p)){
                    $public=$this->data($p);$data['extensions']=isset($data['extensions'])?(array)$data['extensions']:[];$data['extensions']['nalichno_availability']=$public;
                    if(array_key_exists('low_stock_remaining',$data))$data['low_stock_remaining']=null;
                    if(isset($data['stock_availability'])){$data['stock_availability']=(array)$data['stock_availability'];$data['stock_availability']['text']=$this->text('', $p);}
                }
            }
            foreach($data as$k=>$v)if(is_array($v))$data[$k]=$walk($v);
            return $data;
        };
        $response->set_data($walk($response->get_data()));return $response;
    }

    public function assets(): void
    {
        wp_enqueue_style('nalichno-availability',plugins_url('availability.css',__FILE__),[],substr(hash_file('sha256',__DIR__.'/availability.css'),0,12));
    }
    public function unregister(): void
    {
        global $wp_filter,$shortcode_tags;
        foreach($wp_filter as$hook=>$callbacks)foreach($callbacks->callbacks as$priority=>$list)foreach($list as$callback){
            if(is_array($callback['function'])&&$callback['function'][0]===$this)remove_filter($hook,$callback['function'],$priority);
        }
        if(isset($shortcode_tags['nalichno_availability'])&&is_array($shortcode_tags['nalichno_availability'])&&$shortcode_tags['nalichno_availability'][0]===$this){
            if($this->previousShortcode!==null)$shortcode_tags['nalichno_availability']=$this->previousShortcode;
            else remove_shortcode('nalichno_availability');
        }
    }

}
