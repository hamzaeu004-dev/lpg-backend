<?php

/*
|--------------------------------------------------------------------------
| Roles & permissions list (single source of truth)
|--------------------------------------------------------------------------
| Each page has a slug and the actions it supports. The permission key is
| "{page}.{action}", e.g. "cylinder-sales.create".
| After adding a page or action here, run: php artisan db:seed --class=RbacSeeder
*/

return [

    // slug => [label, actions]
    'pages' => [
        'dashboard' => ['label' => 'Dashboard', 'actions' => ['view']],
        'cylinder-sales' => ['label' => 'Cylinder Sale', 'actions' => ['view', 'create', 'update', 'delete']],
        'gas-sales' => ['label' => 'Parchun Sale', 'actions' => ['view', 'create', 'update', 'delete']],
        // Same prices for every branch; this page also shows the purchase cost
        'sale-prices' => ['label' => 'Sale Prices', 'actions' => ['view', 'update']],
        'customers' => ['label' => 'Customers', 'actions' => ['view', 'create', 'update', 'delete']],
        'customer-payments' => ['label' => 'Customer Payments & Returns', 'actions' => ['view', 'create', 'update', 'delete']],
        // 'price' = set the price of stock saved without a price (branch users add stock, admin prices it)
        'gas-purchases' => ['label' => 'Gas Purchase', 'actions' => ['view', 'create', 'update', 'delete', 'price']],
        'cylinder-purchases' => ['label' => 'Cylinder Purchase', 'actions' => ['view', 'create', 'update', 'delete', 'price']],
        'suppliers' => ['label' => 'Suppliers', 'actions' => ['view', 'create', 'update', 'delete']],
        'supplier-payments' => ['label' => 'Supplier Payments', 'actions' => ['view', 'create', 'update', 'delete']],
        // 'transfer' = send cylinders to another branch and receive them
        'stock' => ['label' => 'Stock', 'actions' => ['view', 'create', 'update', 'delete', 'transfer']],
        // 'sell' = sell products only (spare parts) from the Products page
        'products' => ['label' => 'Products', 'actions' => ['view', 'create', 'update', 'delete', 'sell']],
        'expenses' => ['label' => 'Expense', 'actions' => ['view', 'create', 'update', 'delete']],
        // Cash from / to people, home, bank and other branches
        'cash-entries' => ['label' => 'Cash In / Out', 'actions' => ['view', 'create', 'update', 'delete']],
        // Milk sale also covers milk customers, waste and sale rates; purchase covers suppliers and the milk report
        'milk-sales' => ['label' => 'Milk Sale & Customers', 'actions' => ['view', 'create', 'update', 'delete']],
        'milk-purchases' => ['label' => 'Milk Purchase, Suppliers & Report', 'actions' => ['view', 'create', 'update', 'delete']],
        // The owner's own committees, separate from the shop. No other role gets it by default.
        'committees' => ['label' => 'Committee', 'actions' => ['view', 'create', 'update', 'delete']],
        // Vehicles and what is spent on them (fuel, repair, documents, driver salary). Owner only by default.
        'vehicles' => ['label' => 'Vehicles', 'actions' => ['view', 'create', 'update', 'delete']],
        // What the business owns and what it is worth. Owner only by default.
        'assets' => ['label' => 'Assets', 'actions' => ['view', 'create', 'update', 'delete']],
        // Staff, their salary and advances. Owner only by default.
        'payroll' => ['label' => 'Payroll', 'actions' => ['view', 'create', 'update', 'delete']],
        'branches' => ['label' => 'Branches', 'actions' => ['view', 'create', 'update', 'delete']],
        // Day Book: 'close' = count the cash and send the day, 'approve' = approve / send back (manager)
        'day-book' => ['label' => 'Day Book', 'actions' => ['view', 'close', 'approve']],
        'reports' => ['label' => 'Reports', 'actions' => ['view']],
        'users' => ['label' => 'Users', 'actions' => ['view', 'create', 'update', 'delete']],
        'roles' => ['label' => 'Roles', 'actions' => ['view', 'create', 'update', 'delete']],
    ],

    // Default roles. Permissions are given only when the role is first created,
    // so changes made later from the app are never overwritten by the seeder.
    // '*' = every permission. 'except' removes keys or whole actions/pages.
    'roles' => [
        'owner' => [
            'name' => 'Owner',
            'description' => 'Full access to everything',
            'is_system' => true,
            'permissions' => '*',
        ],
        'manager' => [
            'name' => 'Manager',
            'description' => 'Runs the business: everything except deleting records and managing users/roles',
            'is_system' => false,
            'permissions' => '*',
            'except_actions' => ['delete'],
            'except_pages' => ['users', 'roles', 'committees', 'vehicles', 'assets', 'payroll'],
        ],
        'salesman' => [
            'name' => 'Salesman',
            'description' => 'Sales counter: sells, adds customers and takes payments',
            'is_system' => false,
            'permissions' => [
                'dashboard.view',
                'cylinder-sales.view', 'cylinder-sales.create',
                'gas-sales.view', 'gas-sales.create',
                'customers.view', 'customers.create', 'customers.update',
                'customer-payments.view', 'customer-payments.create',
                'stock.view', 'stock.transfer',
                'products.view', 'products.sell',
                'day-book.view', 'day-book.close',
                'cash-entries.view', 'cash-entries.create',
                'milk-sales.view', 'milk-sales.create',
            ],
        ],
    ],
];
