<?php
/**
 * products.php  (PetWorld)
 * Tables: products, categories, animals, suppliers (see db_petpatron.sql)
 */

declare(strict_types=1);
session_start();

// ---------- 1. MySQL connection ----------
$dbHost = 'localhost';
$dbName = 'db_petpatron';
$dbUser = 'root';
$dbPass = '';

try {
    $pdo = new PDO(
        "mysql:host=$dbHost;dbname=$dbName;charset=utf8mb4",
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $ex) {
    die('Could not connect to the database.');
}

// ---------- Helper functions ----------
function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// Gets a string from $_GET/$_POST (arrays and missing values give '')
function field(array $src, string $key): string
{
    $v = $src[$key] ?? '';
    return is_string($v) ? trim($v) : '';
}

// price DECIMAL(6,2): up to 4 digits before the point and up to 2 after
function validPrice(string $v): bool
{
    return preg_match('/^\d{1,4}(\.\d{1,2})?$/', $v) === 1;
}

// stock_quantity: whole number >= 0
function validStock(string $v): bool
{
    return preg_match('/^\d{1,9}$/', $v) === 1;
}

// Lookup tables for the dropdown lists and for validation
$categories = $pdo->query('SELECT category_id, category_name FROM categories ORDER BY category_name')->fetchAll();
$animals    = $pdo->query('SELECT animal_id, animal_name FROM animals ORDER BY animal_name')->fetchAll();
$suppliers  = $pdo->query('SELECT supplier_id, supplier_name FROM suppliers ORDER BY supplier_name')->fetchAll();

$categoryIds = array_map('strval', array_column($categories, 'category_id'));
$animalIds   = array_map('strval', array_column($animals, 'animal_id'));
$supplierIds = array_map('strval', array_column($suppliers, 'supplier_id'));

// Current search and filter (GET)
$search     = field($_GET, 'q');
$categoryId = field($_GET, 'category');
if (!ctype_digit($categoryId)) {
    $categoryId = '';
}
$filterQs = http_build_query(array_filter(['q' => $search, 'category' => $categoryId], fn($v) => $v !== ''));
$self     = 'products.php' . ($filterQs !== '' ? '?' . $filterQs : '');

$errors = [];
$old    = ['name' => '', 'category_id' => '', 'animal_id' => '', 'supplier_id' => '', 'price' => '', 'stock' => ''];

// ---------- 2. Handling POST ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = field($_POST, 'action');

    // ----- Adding a product (INSERT) -----
    if ($action === 'add') {
        $old = [
            'name'        => field($_POST, 'name'),
            'category_id' => field($_POST, 'category_id'),
            'animal_id'   => field($_POST, 'animal_id'),
            'supplier_id' => field($_POST, 'supplier_id'),
            'price'       => field($_POST, 'price'),
            'stock'       => field($_POST, 'stock'),
        ];

        // Server-side validation
        if ($old['name'] === '') {
            $errors[] = 'Product name is required.';
        } elseif (mb_strlen($old['name']) > 150) {
            $errors[] = 'Product name must be at most 150 characters.';
        }
        if (!in_array($old['category_id'], $categoryIds, true)) {
            $errors[] = 'Please choose a valid category.';
        }
        if (!in_array($old['animal_id'], $animalIds, true)) {
            $errors[] = 'Please choose a valid animal.';
        }
        if (!in_array($old['supplier_id'], $supplierIds, true)) {
            $errors[] = 'Please choose a valid supplier.';
        }
        if (!validPrice($old['price'])) {
            $errors[] = 'Price must be a number from 0 to 9999.99 (max 2 decimals).';
        }
        if (!validStock($old['stock'])) {
            $errors[] = 'Stock quantity must be a whole number, 0 or more.';
        }

        if (!$errors) {
            $stmt = $pdo->prepare(
                'INSERT INTO products (product_name, category_id, animal_id, supplier_id, price, stock_quantity)
                 VALUES (:name, :category_id, :animal_id, :supplier_id, :price, :stock)'
            );
            $stmt->execute([
                ':name'        => $old['name'],
                ':category_id' => (int)$old['category_id'],
                ':animal_id'   => (int)$old['animal_id'],
                ':supplier_id' => (int)$old['supplier_id'],
                ':price'       => $old['price'],
                ':stock'       => (int)$old['stock'],
            ]);
            // Post/Redirect/Get: refreshing the page will not resubmit the form
            $_SESSION['flash'] = 'Product "' . $old['name'] . '" was added.';
            header('Location: products.php');
            exit;
        }
    }

    // ----- Updating price and stock (UPDATE) -----
    if ($action === 'update') {
        $idStr = field($_POST, 'product_id');
        $price = field($_POST, 'price');
        $stock = field($_POST, 'stock');

        if (!ctype_digit($idStr) || (int)$idStr < 1) {
            $errors[] = 'Invalid product ID.';
        }
        if (!validPrice($price)) {
            $errors[] = 'Update: price must be a number from 0 to 9999.99 (max 2 decimals).';
        }
        if (!validStock($stock)) {
            $errors[] = 'Update: stock quantity must be a whole number, 0 or more.';
        }

        if (!$errors) {
            $id = (int)$idStr;
            $check = $pdo->prepare('SELECT 1 FROM products WHERE product_id = :id');
            $check->execute([':id' => $id]);

            if (!$check->fetchColumn()) {
                $errors[] = "Product #$id was not found.";
            } else {
                $stmt = $pdo->prepare('UPDATE products SET price = :price, stock_quantity = :stock WHERE product_id = :id');
                $stmt->execute([':price' => $price, ':stock' => (int)$stock, ':id' => $id]);
                $_SESSION['flash'] = "Product #$id was updated.";
                header('Location: ' . $self);
                exit;
            }
        }
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ---------- 3. Search and filter (SELECT + JOIN) ----------
// LEFT JOIN: category/animal/supplier in the products table can be NULL,
// and such products must still be shown.
$sql = 'SELECT p.product_id, p.product_name, p.price, p.stock_quantity,
               c.category_name, a.animal_name, s.supplier_name
        FROM products p
        LEFT JOIN categories c ON c.category_id = p.category_id
        LEFT JOIN animals    a ON a.animal_id   = p.animal_id
        LEFT JOIN suppliers  s ON s.supplier_id = p.supplier_id';

$where  = [];
$params = [];

if ($search !== '') {
    $where[] = 'p.product_name LIKE :search';
    $params[':search'] = '%' . $search . '%';
}
if ($categoryId !== '') {
    $where[] = 'p.category_id = :category';
    $params[':category'] = (int)$categoryId;
}
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY p.product_name';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Products | PetWorld</title>
    <link rel="stylesheet" href="StyleSheet.css">
    <style>
        /* Styles for the products page only */
        .products-page { max-width: 1100px; margin: 0 auto; padding: 30px 20px; }
        .msg-ok  { background: #e6f4e6; border: 1px solid #8fbc8f; padding: 10px 14px; border-radius: 8px; }
        .msg-err { background: #fdeaea; border: 1px solid #c0392b; color: #8e2a20; padding: 10px 14px; border-radius: 8px; }
        .msg-err p { margin: 4px 0; }
        .filter-form { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin: 20px 0; }
        .filter-form input, .filter-form select,
        .add-form input, .add-form select { padding: 8px; border: 1px solid #bbb; border-radius: 6px; font-size: 14px; }
        .table-wrap { overflow-x: auto; }
        table { border-collapse: collapse; width: 100%; background: #fff; }
        th, td { border: 1px solid #ddd; padding: 8px 10px; text-align: left; font-size: 14px; }
        th { background: #8fbc8f; color: #fff; }
        td input[type=text] { width: 80px; padding: 5px; }
        td input.stock { width: 70px; }
        .btn-small { background: #6b4f3a; color: #fff; border: 0; padding: 6px 14px; border-radius: 14px; cursor: pointer; font-weight: bold; }
        .btn-small:hover { background: #5a4030; }
        .add-form { background: #fff; border: 2px solid #8fbc8f; border-radius: 12px; padding: 20px; max-width: 520px; }
        .add-form label { display: block; margin-bottom: 12px; font-weight: bold; }
        .add-form input, .add-form select { display: block; width: 100%; box-sizing: border-box; margin-top: 4px; font-weight: normal; }
        td a { color: #6b4f3a; font-weight: bold; }
    </style>
</head>
<body>
<!-- ===== HEADER ===== -->
<header class="header">
    <div class="container">
        <h2 class="logo">PetWorld</h2>
        <nav class="navbar">
            <a href="index.html">Home</a>
            <a href="about.html">About Us</a>
            <a href="products.php">Products</a>
            <a href="contact.html">Contact</a>
        </nav>
        <a href="products.php" class="btn">Shop Now</a>
    </div>
</header>

<main class="products-page">
    <h1>Our Products</h1>

    <?php if ($flash): ?>
        <p class="msg-ok"><?= h($flash) ?></p>
    <?php endif; ?>
    <?php if ($errors): ?>
        <div class="msg-err">
            <?php foreach ($errors as $err): ?><p><?= h($err) ?></p><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- Search and category filter -->
    <form method="get" class="filter-form">
        <input type="text" name="q" placeholder="Search by product name" value="<?= h($search) ?>">
        <select name="category">
            <option value="">All categories</option>
            <?php foreach ($categories as $c): ?>
                <option value="<?= (int)$c['category_id'] ?>" <?= $categoryId === (string)$c['category_id'] ? 'selected' : '' ?>>
                    <?= h($c['category_name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn-small">Search</button>
        <a href="products.php">Reset</a>
    </form>

    <!-- Products table; the price and stock fields are submitted through the form in the last cell (form= attribute) -->
    <div class="table-wrap">
        <table>
            <tr>
                <th>Product</th><th>Category</th><th>Animal</th><th>Supplier</th>
                <th>Price (&euro;)</th><th>Stock</th><th>Update</th>
            </tr>
            <?php if (!$products): ?>
                <tr><td colspan="7">No products found.</td></tr>
            <?php endif; ?>
            <?php foreach ($products as $p): $fid = 'upd-' . (int)$p['product_id']; ?>
                <tr>
                    <td><a href="product_details.php?id=<?= (int)$p['product_id'] ?>"><?= h($p['product_name']) ?></a></td>
                    <td><?= h($p['category_name'] ?? '—') ?></td>
                    <td><?= h($p['animal_name'] ?? '—') ?></td>
                    <td><?= h($p['supplier_name'] ?? '—') ?></td>
                    <td><input type="text" name="price" form="<?= $fid ?>" value="<?= h(number_format((float)$p['price'], 2, '.', '')) ?>"></td>
                    <td><input type="text" name="stock" class="stock" form="<?= $fid ?>" value="<?= (int)$p['stock_quantity'] ?>"></td>
                    <td>
                        <form method="post" action="<?= h($self) ?>" id="<?= $fid ?>">
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="product_id" value="<?= (int)$p['product_id'] ?>">
                            <button type="submit" class="btn-small">Save</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>

    <!-- Add product form -->
    <h2>Add a product</h2>
    <form method="post" action="products.php" class="add-form">
        <input type="hidden" name="action" value="add">

        <label>Name
            <input type="text" name="name" maxlength="150" value="<?= h($old['name']) ?>">
        </label>
        <label>Category
            <select name="category_id">
                <option value="">-- choose --</option>
                <?php foreach ($categories as $c): ?>
                    <option value="<?= (int)$c['category_id'] ?>" <?= $old['category_id'] === (string)$c['category_id'] ? 'selected' : '' ?>><?= h($c['category_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Animal
            <select name="animal_id">
                <option value="">-- choose --</option>
                <?php foreach ($animals as $a): ?>
                    <option value="<?= (int)$a['animal_id'] ?>" <?= $old['animal_id'] === (string)$a['animal_id'] ? 'selected' : '' ?>><?= h($a['animal_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Supplier
            <select name="supplier_id">
                <option value="">-- choose --</option>
                <?php foreach ($suppliers as $s): ?>
                    <option value="<?= (int)$s['supplier_id'] ?>" <?= $old['supplier_id'] === (string)$s['supplier_id'] ? 'selected' : '' ?>><?= h($s['supplier_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Price (&euro;)
            <input type="text" name="price" placeholder="e.g. 12.99" value="<?= h($old['price']) ?>">
        </label>
        <label>Stock quantity
            <input type="text" name="stock" placeholder="e.g. 20" value="<?= h($old['stock']) ?>">
        </label>
        <button type="submit" class="btn-small">Add product</button>
    </form>
</main>

<!-- ===== FOOTER ===== -->
<footer class="footer">
    <div class="footer-text">
        <h3>PetWorld</h3>
        <p>A small shop with clear prices and honest products.</p>
        <div class="footer-links">
            <a href="index.html">Home</a>
            <a href="about.html">About Us</a>
            <a href="products.php">Products</a>
            <a href="contact.html">Contact</a>
        </div>
    </div>
</footer>
</body>
</html>
