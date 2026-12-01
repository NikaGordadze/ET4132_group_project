<?php
// connect to the database (change these to match your setup)
$conn = new mysqli("localhost", "root", "", "db_ET4132_Group1");
if ($conn->connect_error) {
    die("Could not connect to the database.");
}

// this will hold an error message if something goes wrong
$error = "";
$product = null;

// step 1: check that an id was given in the url
if (!isset($_GET["id"]) || $_GET["id"] === "") {
    $error = "No product ID was given.";
}
// step 2: check that the id is a whole number
elseif (!ctype_digit($_GET["id"])) {
    $error = "Invalid product ID.";
}
else {
    $id = (int) $_GET["id"];

    // step 3: get the product using a prepared statement and joins
    $sql = "SELECT p.product_name, p.price, p.stock_quantity,
                   c.category_name, a.animal_name,
                   s.supplier_name, s.email, s.phone
            FROM Products p
            JOIN Categories c ON p.category_id = c.category_id
            JOIN Animals a ON p.animal_id = a.animal_id
            JOIN Suppliers s ON p.supplier_id = s.supplier_id
            WHERE p.product_id = ?";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $result = $stmt->get_result();

    // step 4: check that a product was found
    if ($result->num_rows == 0) {
        $error = "Product not found.";
    } else {
        $product = $result->fetch_assoc();
    }
    $stmt->close();
}
$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Product Details - PetWorld</title>
  <link rel="stylesheet" href="style.css">
</head>
<body>

  <nav>
    <a href="index.html">Home</a>
    <a href="about.html">About Us</a>
    <a href="products.php">Products</a>
    <a href="contact.html">Contact Us</a>
  </nav>

  <main>
    <h1>Product Details</h1>

    <?php if ($error != ""): ?>
      <!-- show the error message -->
      <p class="error"><?php echo htmlspecialchars($error); ?></p>
    <?php else: ?>
      <!-- show the product -->
      <div class="card">
      <h2><?php echo htmlspecialchars($product["product_name"]); ?></h2>
      <p>Category: <?php echo htmlspecialchars($product["category_name"]); ?></p>
      <p>Animal: <?php echo htmlspecialchars($product["animal_name"]); ?></p>
      <p class="price">&euro;<?php echo number_format($product["price"], 2); ?></p>
      <p>In stock: <?php echo (int) $product["stock_quantity"]; ?></p>

      <h3>Supplier</h3>
      <p><?php echo htmlspecialchars($product["supplier_name"]); ?></p>
      <p>Email: <?php echo htmlspecialchars($product["email"]); ?></p>
      <p>Phone: <?php echo htmlspecialchars($product["phone"]); ?></p>
      </div>
    <?php endif; ?>

    <p><a href="products.php">&larr; Back to products</a></p>
  </main>

  <footer>
    <p>PetWorld - making pet shopping simple.</p>
  </footer>

</body>
</html>
