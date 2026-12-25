<?php
/**
 * Plugin Name: Tradky Property Listings
 * Description: Theme-independent rental and sale listings and public property search.
 * Version: 0.2.1
 * Author: Kenney Designs
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * License: GPL-2.0-or-later
 * Text Domain: tradky-property-listings
 */
namespace Tradky\Listings;
defined('ABSPATH') || exit;
const TYPE = 'tradky_property';
const OPT = 'tradky_listings_config';
const TAX = 'tradky_property_type';
const STATES = ['available'=>'Available','coming-soon'=>'Coming soon','pending'=>'Pending','rented'=>'Rented','sold'=>'Sold','archived'=>'Archived','hidden'=>'Hidden'];
const VISIBLE = ['available','coming-soon','pending'];
const MODES = ['rent'=>'For rent','sale'=>'For sale'];
const FIELDS = ['address'=>'Street address','city'=>'City','region'=>'State / region','zip'=>'Postal code','price'=>'Price','beds'=>'Bedrooms','baths'=>'Bathrooms','area'=>'Floor area','amenities'=>'Amenities','terms'=>'Lease or sale terms','photos'=>'Gallery image IDs'];
function key_for(string $k): string { return '_tradky_'.$k; }
function get(int $id, string $key): string { return (string) get_post_meta($id,key_for($key),true); }
function config(): array {
    return array_replace(['company'=>get_bloginfo('name'),'currency'=>'USD','unit'=>'sq ft','email'=>'','preset'=>'mixed','pages'=>[]], (array)get_option(OPT,[]));
}
function init(): void {
    register_post_type(TYPE, [
        'labels'=>['name'=>'Tradky Listings','singular_name'=>'Property','add_new_item'=>'Add Property','edit_item'=>'Edit Property'],
        'public'=>true,'has_archive'=>true,'exclude_from_search'=>true,'show_in_rest'=>false,
        'rewrite'=>['slug'=>'tradky-property','with_front'=>false],'menu_icon'=>'dashicons-building',
        'supports'=>['title','editor','thumbnail','excerpt'],
        'capability_type'=>['tradky_property','tradky_properties'],'map_meta_cap'=>true,
    ]);
    register_taxonomy(TAX,[TYPE],['label'=>'Property Types','public'=>false,'show_ui'=>true,'show_admin_column'=>true,'hierarchical'=>true]);
    foreach (['listings'=>'Tradky Listings','search'=>'Tradky Property Search','agents'=>'Tradky Agents'] as $block=>$name) {
        add_shortcode('tradky_'.$block, __NAMESPACE__.'\\'.$block);
        if (function_exists('register_block_type')) {
            register_block_type('tradky-listings/'.$block,[
              'api_version'=>3,'title'=>$name,'category'=>'widgets','editor_script'=>'tradky-listings-editor',
              'render_callback'=>static function() use ($block) { return call_user_func(__NAMESPACE__.'\\'.$block); },
            ]);
        }
    }
}
add_action('init',function() { wp_register_script('tradky-listings-editor',plugins_url('assets/blocks.js',__FILE__),['wp-blocks','wp-element','wp-components'],'0.1.0',true); init(); });
register_activation_hook(__FILE__,function(){
    init();
    if ($admin=get_role('administrator')) {
        foreach (get_post_type_object(TYPE)->cap as $cap) {
            if ($cap!=='read' && $cap!=='read_tradky_property' && $cap!=='edit_tradky_property' && $cap!=='delete_tradky_property') $admin->add_cap($cap);
        }
        $admin->add_cap('publish_tradky_properties');
    }
    foreach (['Apartment','House','Townhome','Condo','Commercial'] as $term) if (!term_exists($term,TAX)) wp_insert_term($term,TAX);
    flush_rewrite_rules(false);
});
register_deactivation_hook(__FILE__,function(){ if (post_type_exists(TYPE)) unregister_post_type(TYPE); flush_rewrite_rules(false); });
add_action('wp_enqueue_scripts',function(){ wp_enqueue_style('tradky-listings',plugins_url('assets/listings.css',__FILE__),[],'0.1.0'); });
function clean_text($input): string { return is_string($input) ? sanitize_text_field(wp_unslash($input)) : ''; }
function public_listing(int $id): bool {
    $p=get_post($id);
    return $p && $p->post_type===TYPE && $p->post_status==='publish' && $p->post_password==='' && in_array(get($id,'availability'),VISIBLE,true);
}
final class ListingDirectory {
    public static function get_for_user(int $id,int $user_id): ?array {
        $p=get_post($id);
        if (!$p || $p->post_type!==TYPE || !(public_listing($id)||($user_id && user_can($user_id,'edit_post',$id)))) return null;
        return ['id'=>$id,'provider'=>'tradky','title'=>get_the_title($id),'url'=>get_permalink($id),'available'=>public_listing($id)];
    }
}
function visibility(): array { return [['key'=>key_for('availability'),'value'=>VISIBLE,'compare'=>'IN']]; }
function search_args(array $input=[]): array {
    $meta=visibility();
    foreach (['city'=>'LIKE','mode'=>'=','availability'=>'='] as $field=>$cmp) {
        $v=substr(clean_text($input['tr_'.$field]??''),0,80);
        if ($field==='mode'&&!isset(MODES[$v])) continue;
        if ($field==='availability'&&!in_array($v,VISIBLE,true)) continue;
        if ($v!=='') $meta[]=['key'=>key_for($field),'value'=>$v,'compare'=>$cmp];
    }
    foreach (['min'=>'DECIMAL(14,2)','max'=>'DECIMAL(14,2)','beds'=>'DECIMAL(5,1)'] as $k=>$cast) {
        $v=clean_text($input['tr_'.$k]??'');
        if ($v!=='' && preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D',$v)) $meta[]=['key'=>key_for($k==='beds'?'beds':'price'),'value'=>$v,'type'=>$cast,'compare'=>$k==='max'?'<=':'>='];
    }
    $args=['post_type'=>TYPE,'post_status'=>'publish','has_password'=>false,'meta_query'=>$meta,'posts_per_page'=>12,
       'paged'=>max(1,min(1000,absint(clean_text($input['tr_page']??'1'))))];
    $term=sanitize_title(clean_text($input['tr_type']??''));
    if ($term!=='') $args['tax_query']=[['taxonomy'=>TAX,'field'=>'slug','terms'=>$term]];
    return $args;
}
add_action('pre_get_posts',function($q) {
    if (!is_admin() && $q->is_main_query() && $q->is_post_type_archive(TYPE)) {
        $args=search_args($_GET); unset($args['paged']);
        foreach($args as $k=>$v) $q->set($k,$v);
    }
});
add_filter('wp_sitemaps_post_types',function($types){unset($types[TYPE]);return $types;});
add_action('template_redirect',function(){
    if (is_singular(TYPE) && !public_listing(get_queried_object_id()) && !current_user_can('edit_post',get_queried_object_id())) {
        global $wp_query;
        $wp_query->set_404(); status_header(404); nocache_headers();
    }
},1);
add_action('rest_api_init',function(){
    register_rest_route('tradky-listings/v1','/properties',[
        'methods'=>'GET','permission_callback'=>'__return_true',
        'callback'=>function($req) {
            $q=new \WP_Query(search_args(array_intersect_key($req->get_query_params(),array_flip(['tr_city','tr_mode','tr_type','tr_availability','tr_min','tr_max','tr_beds','tr_page']))));
            $out=[];
            foreach($q->posts as $p) if(public_listing($p->ID)) $out[]=['id'=>$p->ID,'title'=>get_the_title($p->ID),'url'=>get_permalink($p->ID),'price'=>get($p->ID,'price'),'city'=>get($p->ID,'city'),'availability'=>get($p->ID,'availability')];
            return rest_ensure_response($out);
        },
    ]);
});
add_action('add_meta_boxes_'.TYPE,function(){ add_meta_box('tradky-details','Property details',__NAMESPACE__.'\\edit_fields',TYPE); });
function edit_fields($p): void {
    $id=$p->ID; wp_nonce_field('tradky_details','tradky_details_nonce');
    echo '<p>Only published, available, coming-soon or pending listings appear publicly. Keep private notes out of public fields.</p>';
    foreach (['mode'=>['Listing purpose',MODES],'availability'=>['Availability',STATES]] as $k=>[$label,$opts]) {
        $current=get($id,$k); if($current==='') $current=$k==='availability'?'hidden':(config()['preset']==='sale'?'sale':'rent');
        echo '<p><label>'.esc_html($label).' <select name="tradky_'.esc_attr($k).'">';
        foreach($opts as $v=>$txt) echo '<option value="'.esc_attr($v).'"'.selected($current,$v,false).'>'.esc_html($txt).'</option>';
        echo '</select></label></p>';
    }
    foreach(FIELDS as $k=>$label) {
        echo '<p><label>'.esc_html($label).' <input class="regular-text" name="tradky_'.esc_attr($k).'" value="'.esc_attr(get($id,$k)).'"></label>';
        if($k==='price') echo ' <span class="description">Amount in '.esc_html(config()['currency']).', without commas.</span>';
        if($k==='photos') echo ' <span class="description">Optional: image IDs from Media Library, separated by commas. Use the featured image for the listing card.</span>';
        echo '</p>';
    }
}
add_action('save_post_'.TYPE,function($id){
    if (wp_is_post_revision($id)||wp_is_post_autosave($id)||!current_user_can('edit_post',$id)||!wp_verify_nonce(clean_text($_POST['tradky_details_nonce']??''),'tradky_details')) return;
    foreach(array_keys(FIELDS+['mode'=>'','availability'=>'']) as $k) {
        $v=substr(clean_text($_POST['tradky_'.$k]??''),0,500);
        if(in_array($k,['price','beds','baths','area'],true)&&$v!==''&&!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D',$v)) continue;
        if($k==='mode'&&!isset(MODES[$v])) continue;
        if($k==='availability'&&!isset(STATES[$v])) continue;
        if($k==='photos'){
            $ids=array_slice(array_unique(array_filter(array_map('absint',explode(',',$v)))),0,12);
            $v=implode(',',array_filter($ids,'wp_attachment_is_image'));
        }
        update_post_meta($id,key_for($k),$v);
    }
});
add_action('admin_menu',function(){ add_submenu_page('edit.php?post_type='.TYPE,'Tradky Setup','Setup','manage_options','tradky-listings-setup',__NAMESPACE__.'\\setup_screen'); });
function setup_screen(): void {
    if(!current_user_can('manage_options')) return;
    $c=config();
    echo '<div class="wrap"><h1>Tradky Listings Setup</h1>';
    if(isset($_GET['saved'])) echo '<div class="notice notice-success"><p>Settings saved. Review your starter pages below; no sample properties were published.</p></div>';
    echo '<form action="'.esc_url(admin_url('admin-post.php')).'" method="post"><input type="hidden" name="action" value="tradky_listings_run_setup">';
    wp_nonce_field('tradky_listings_run_setup');
    foreach(['company'=>'Company or brand name','currency'=>'Currency code (e.g. USD)','unit'=>'Floor area unit','email'=>'Public office email (optional)'] as $k=>$label){
        echo '<p><label>'.esc_html($label).' <input type="'.($k==='email'?'email':'text').'" name="'.esc_attr($k).'" value="'.esc_attr($c[$k]).'"></label></p>';
    }
    echo '<p><label>Portfolio <select name="preset">';
    foreach(['rent'=>'Rental','sale'=>'Sales','mixed'=>'Mixed'] as $v=>$label) echo '<option value="'.esc_attr($v).'"'.selected($c['preset'],$v,false).'>'.esc_html($label).'</option>';
    echo '</select></label></p><p><label><input type="checkbox" name="pages" value="1" checked> Create missing starter pages as drafts</label></p>';
    submit_button('Save setup');echo '</form><h2>Starter pages</h2><ul>';
    foreach($c['pages'] as $k=>$id) if($p=get_post($id)) echo '<li><a href="'.esc_url(get_edit_post_link($p->ID,'raw')).'">'.esc_html($p->post_title).'</a> ('.esc_html($p->post_status).')</li>';
    echo '</ul><p>Publish the drafts when ready. Setup never changes your homepage.</p></div>';
}
function starter_pages(array $pages): array {
    foreach(['listings'=>['Properties','tradky-properties'],'search'=>['Find a Property','tradky-property-search'],'agents'=>['Agents and Contact','tradky-agents']] as $k=>[$title,$slug]){
        $p=isset($pages[$k])?get_post((int)$pages[$k]):null;
        if($p&&$p->post_type==='page'&&$p->post_status!=='trash'&&get_post_meta($p->ID,'_tradky_setup_page',true)===$k) continue;
        $found=get_posts(['post_type'=>'page','post_status'=>['publish','draft','private','pending'],'posts_per_page'=>1,'fields'=>'ids','meta_key'=>'_tradky_setup_page','meta_value'=>$k]);
        if($found){$pages[$k]=(int)$found[0];continue;}
        if(get_page_by_path($slug)) $slug.='-directory';
        $id=wp_insert_post(['post_type'=>'page','post_status'=>'draft','post_title'=>$title,'post_name'=>$slug,'post_content'=>'[tradky_'.$k.']','meta_input'=>['_tradky_setup_page'=>$k]],true);
        if(!is_wp_error($id)&&$id) $pages[$k]=(int)$id;
    }
    return $pages;
}
add_action('admin_post_tradky_listings_run_setup',function(){
    if(!current_user_can('manage_options')||($_SERVER['REQUEST_METHOD']??'')!=='POST') wp_die('Not permitted.','',['response'=>403]);
    check_admin_referer('tradky_listings_run_setup');$c=config();
    $currency=strtoupper(clean_text($_POST['currency']??'')); if(preg_match('/^[A-Z]{3}$/D',$currency)) $c['currency']=$currency;
    foreach(['company','unit'] as $k) if(($v=substr(clean_text($_POST[$k]??''),0,120))!=='') $c[$k]=$v;
    $c['email']=sanitize_email(clean_text($_POST['email']??''));$preset=clean_text($_POST['preset']??'mixed');
    if(in_array($preset,['rent','sale','mixed'],true)) $c['preset']=$preset;
    if(clean_text($_POST['pages']??'')==='1') $c['pages']=starter_pages($c['pages']);
    update_option(OPT,$c,false);
    wp_safe_redirect(add_query_arg(['post_type'=>TYPE,'page'=>'tradky-listings-setup','saved'=>'1'],admin_url('edit.php')));exit;
});
function price(int $id): string {
    $v=get($id,'price');
    if($v==='') return 'Contact for pricing';
    return config()['currency'].' '.number_format_i18n((float)$v,((float)$v===(float)(int)$v?0:2)).(get($id,'mode')==='rent'?' / month':'');
}
function cards(\WP_Query $q): string {
    $out='<div class="tradky-listings-grid">';$n=0;
    foreach($q->posts as $p){$id=$p->ID;if(!public_listing($id))continue;++$n;
        $out.='<article><a href="'.esc_url(get_permalink($id)).'">'.get_the_post_thumbnail($id,'medium_large',['loading'=>'lazy']).'<h3>'.esc_html(get_the_title($id)).'</h3></a><p>'.esc_html(price($id)).'</p><p>'.esc_html(trim(implode(' · ',array_filter([get($id,'city'),get($id,'beds')!==''?get($id,'beds').' beds':'',STATES[get($id,'availability')]??''])))).'</p></article>';
    }
    if(!$n) $out.='<p>No matching properties.</p>';
    $out.='</div>';
    if($q->max_num_pages>1) {
        $curr=max(1,(int)$q->get('paged'));$out.='<nav class="tradky-pagination" aria-label="Property pages">';
        if($curr>1)$out.='<a href="'.esc_url(add_query_arg('tr_page',$curr-1)).'">Previous</a> ';
        $out.='<span>'.esc_html($curr.' / '.$q->max_num_pages).'</span>';
        if($curr<$q->max_num_pages)$out.=' <a href="'.esc_url(add_query_arg('tr_page',$curr+1)).'">Next</a>';
        $out.='</nav>';
    }
    return $out;
}
function listings($atts=[]): string { return cards(new \WP_Query(search_args($_GET))); }
function search($atts=[]): string {
    $target=get_permalink()?:get_post_type_archive_link(TYPE);
    $out='<form class="tradky-filters" method="get" action="'.esc_url($target).'">';
    $routing=[];parse_str((string)wp_parse_url($target,PHP_URL_QUERY),$routing);
    foreach(array_intersect_key($routing,array_flip(['page_id','p','pagename'])) as $k=>$v) {
        if(is_scalar($v))$out.='<input type="hidden" name="'.esc_attr($k).'" value="'.esc_attr((string)$v).'">';
    }
    foreach(['city'=>'City','min'=>'Minimum price','max'=>'Maximum price','beds'=>'Minimum bedrooms'] as $k=>$label) $out.='<label>'.esc_html($label).'<input name="tr_'.esc_attr($k).'" type="'.($k==='city'?'text':'number').'" value="'.esc_attr(clean_text($_GET['tr_'.$k]??'')).'"'.($k==='city'?'':' min="0" step="0.01"').'></label>';
    $terms=get_terms(['taxonomy'=>TAX,'hide_empty'=>false]);$types=[];
    if(!is_wp_error($terms)) foreach($terms as $term)$types[$term->slug]=$term->name;
    foreach(['mode'=>['Purpose',MODES],'type'=>['Property type',$types],'availability'=>['Availability',array_intersect_key(STATES,array_flip(VISIBLE))]] as $k=>[$label,$opts]){
        $out.='<label>'.esc_html($label).'<select name="tr_'.esc_attr($k).'"><option value="">Any</option>';
        foreach($opts as $value=>$txt)$out.='<option value="'.esc_attr($value).'"'.selected(clean_text($_GET['tr_'.$k]??''),$value,false).'>'.esc_html($txt).'</option>';
        $out.='</select></label>';
    }
    return $out.'<button type="submit">Search properties</button></form>'.listings();
}
function agents($atts=[]): string {
    $c=config();
    return '<div class="tradky-agent"><p>'.esc_html($c['company']).'</p>'.($c['email']?'<p><a href="'.esc_url('mailto:'.$c['email']).'">Contact the property office</a></p>':'').'</div>';
}
/**
 * Limit third-party listing action HTML to form markup needed by the public
 * intake integration. WordPress filters any allowed inline style and URL.
 *
 * @return array<string, array<string, bool>> Allowed tags and attributes.
 */
function listing_action_html(): array {
    return [
        'section'  => ['class'=>true, 'style'=>true, 'aria-label'=>true],
        'div'      => ['class'=>true, 'hidden'=>true],
        'h2'       => ['class'=>true],
        'h3'       => ['class'=>true],
        'p'        => ['class'=>true, 'role'=>true],
        'a'        => ['href'=>true, 'class'=>true, 'rel'=>true],
        'form'     => ['method'=>true, 'action'=>true, 'class'=>true, 'aria-label'=>true],
        'label'    => ['for'=>true],
        'input'    => ['type'=>true, 'name'=>true, 'value'=>true, 'id'=>true, 'required'=>true,
                       'autocomplete'=>true, 'maxlength'=>true, 'min'=>true, 'tabindex'=>true],
        'textarea' => ['name'=>true, 'id'=>true, 'required'=>true, 'rows'=>true, 'maxlength'=>true],
        'button'   => ['type'=>true, 'class'=>true],
    ];
}
add_filter('the_content',function($html){
    if(!is_singular(TYPE)||!is_main_query()||!in_the_loop()||is_feed()||!public_listing(get_the_ID()))return $html;
    $id=get_the_ID();$out='<section class="tradky-details" aria-label="Property details"><h2>'.esc_html(price($id)).'</h2>';
    $out.='<p>'.esc_html(STATES[get($id,'availability')]??'').'</p><dl>';
    foreach(FIELDS as $k=>$label) if(!in_array($k,['price','photos'],true)&&($val=get($id,$k))!=='')$out.='<dt>'.esc_html($label).'</dt><dd>'.esc_html($val.($k==='area'?' '.config()['unit']:'')).'</dd>';
    $out.='</dl><div class="tradky-gallery">';
    foreach(array_filter(array_map('absint',explode(',',get($id,'photos')))) as $img) if(wp_attachment_is_image($img))$out.=wp_get_attachment_image($img,'medium_large',false,['loading'=>'lazy']);
    /**
     * Filters markup appended to a public property detail view.
     *
     * @param string $actions     Action/form markup.
     * @param int    $listing_id  Property post ID.
     */
    $actions=apply_filters('tradky_listing_actions','',$id);
    if(!is_string($actions)) $actions='';
    return $html.$out.'</div></section>'.wp_kses($actions,listing_action_html(),['http','https','mailto']);
},30);
