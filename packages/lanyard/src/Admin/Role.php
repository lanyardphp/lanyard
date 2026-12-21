<?php

namespace Lanyard\Admin;

/**
 * The fixed admin roles. An owner may do everything and is never scoped;
 * an app admin looks after apps, an access admin who may use them, each
 * over every app and group or narrowed to one (RoleScope). What each may do
 * is Ability's.
 */
enum Role: string
{
    case Owner = 'owner';
    case AppAdmin = 'app-admin';
    case AccessAdmin = 'access-admin';
}
