# SaveFood REST API

Backend REST API untuk aplikasi **SaveFood** (Food Rescue Marketplace, model transaksi **Pickup Only**), dibangun menggunakan **Laravel 13**, **Laravel Sanctum**, dan **MySQL**.

Repository aplikasi mobile Flutter: [RafiAF29/savefood](https://github.com/RafiAF29/savefood)

## Features

- **Authentication (Sanctum)**: Register (`customer` / `merchant`), Login, Logout, User Profile
- **Public Food Catalog**: Categories, available food search & filter, featured discount deals, food detail
- **Merchant Management**: Dashboard stats, food listing CRUD + image upload, toggle active, profile management
- **Order System**: Transactional stock reservation (`lockForUpdate`), pickup-only status workflow (`pending -> accepted -> ready -> picked_up`), customer cancellation & merchant rejection with automatic stock restoration
- **Admin Console**: Platform overview stats, merchant verification, food listing moderation, user management

## Requirements

- PHP >= 8.2 (tested on PHP 8.3.30)
- Composer
- MySQL 8.x

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
# Configure MySQL credentials (DB_DATABASE=savefood) in .env
php artisan migrate --seed
php artisan storage:link
php artisan serve
```

## Demo Accounts (Seeder)

| Role | Email | Password |
|------|-------|----------|
| Admin | `admin@savefood.com` | `password123` |
| Merchant 1 | `merchant@savefood.com` | `password123` |
| Merchant 2 | `merchant2@savefood.com` | `password123` |
| Customer | `customer@savefood.com` | `password123` |

## Testing

```bash
php artisan test
```

Feature test suite mencakup `AuthApiTest`, `FoodCatalogTest`, `MerchantFoodCrudTest`, `OrderWorkflowTest`, dan `AdminApiTest` menggunakan SQLite `:memory:`.
