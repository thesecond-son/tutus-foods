<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PageView extends Model
{
    public const UPDATED_AT = null;

    /** page_type => label shown in the admin, in the order a buyer usually goes. */
    public const PAGE_TYPES = [
        'home' => 'Home page',
        'shop' => 'Shop',
        'christmas' => 'Christmas shop',
        'product' => 'Product',
        'cart' => 'Cart',
        'checkout' => 'Checkout',
        'order_confirmed' => 'Order confirmed',
        'blog' => 'Blog list',
        'blog_post' => 'Blog post',
        'about' => 'About',
        'contact' => 'Contact',
        'corporate' => 'Corporate orders',
        'other' => 'Other pages',
    ];

    protected $fillable = ['page_type', 'path', 'subject', 'visitor_hash', 'source', 'created_at'];
}
