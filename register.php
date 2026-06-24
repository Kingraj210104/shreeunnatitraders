<?php
session_start();
include './_conn.php';

// Function to generate a random salt
function generateSalt($length = 16) {
    return bin2hex(random_bytes($length / 2));
}

$register_success = false;
$register_error = "";

if (isset($_POST['submit'])) {
    $user_name = $_POST['user_name'];
    $email = $_POST['email'];
    $pass = $_POST['password'];
    $user_type = $_POST['user_type'];
    $user_roll = $_POST['user_roll'];

    // Check if user already exists
    $check_stmt = $conn->prepare("SELECT email FROM users WHERE email = ?");
    $check_stmt->bind_param("s", $email);
    $check_stmt->execute();
    $check_res = $check_stmt->get_result();

    if ($check_res->num_rows > 0) {
        $register_error = "Account with this email already exists.";
    } else {
        // Prepare security
        $salt = generateSalt();
        $saltedPW = $pass . $salt;
        $hashedPW = hash('sha256', $saltedPW);

        // Insert new user
        $stmt = $conn->prepare("INSERT INTO users (email, password, user_type, user_roll, salt, user_name) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("ssssss", $email, $hashedPW, $user_type, $user_roll, $salt, $user_name);

        if ($stmt->execute()) {
            $register_success = true;
        } else {
            $register_error = "Internal System Error during registration.";
        }
        $stmt->close();
    }
    $check_stmt->close();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Establish Identity | Shree Unnati</title>
    
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/sweetalert@2.1.2/dist/sweetalert.min.js"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;700;900&display=swap" rel="stylesheet">

    <style>
        :root { --orange: #ff6600; --black: #000000; }
        body { background: var(--black); color: #fff; font-family: 'Inter', sans-serif; overflow: hidden; }

        .bg-glow {
            position: fixed; top: 50%; left: 50%; width: 600px; height: 600px;
            background: radial-gradient(circle, rgba(255, 102, 0, 0.08) 0%, rgba(0,0,0,0) 70%);
            transform: translate(-50%, -50%); z-index: -1;
        }

        .bright-text { color: #ffffff; text-shadow: 0 0 10px rgba(255,255,255,0.2); }
        .orange-glow { color: var(--orange); text-shadow: 0 0 15px rgba(255, 102, 0, 0.5); }

        .login-card {
            background: #0a0a0a;
            border: 1px solid rgba(255, 255, 255, 0.1);
            position: relative;
            box-shadow: 0 0 50px rgba(0,0,0,1);
        }
        .login-card::before {
            content: ''; position: absolute; top: -1px; left: -1px; right: -1px; bottom: -1px;
            background: linear-gradient(45deg, var(--orange), transparent, var(--orange));
            z-index: -1; opacity: 0.3; transition: 0.5s;
        }
        .login-card:hover::before { opacity: 1; }

        .char { display: inline-block; transition: 0.1s linear; pointer-events: none; }

        .input-field {
            background: #111; border: 1px solid #222; color: #fff;
            padding: 12px 15px; border-radius: 4px; transition: 0.3s;
        }
        .input-field:focus { border-color: var(--orange); box-shadow: 0 0 10px rgba(255,102,0,0.2); outline: none; }

        .btn-submit {
            background: var(--orange); color: #000; font-weight: 900;
            padding: 15px; text-transform: uppercase; letter-spacing: 2px;
            transition: 0.4s; border: none; width: 100%;
        }
        .btn-submit:hover { letter-spacing: 4px; box-shadow: 0 0 30px var(--orange); }

        #spotlight {
            position: fixed; width: 300px; height: 300px;
            background: radial-gradient(circle, rgba(255, 102, 0, 0.15) 0%, rgba(0,0,0,0) 70%);
            pointer-events: none; z-index: 9999; border-radius: 50%;
            transform: translate(-50%, -50%);
        }
    </style>
</head>
<body class="flex items-center justify-center min-h-screen">

    <div id="spotlight"></div>
    <div class="bg-glow"></div>

    <?php if ($register_success): ?>
        <script>
            swal("Identity Establish", "New user credentials successfully stored in core database.", "success")
            .then(() => { window.location.href = 'login.php'; });
        </script>
    <?php endif; ?>

    <?php if (!empty($register_error)): ?>
        <script>swal("Access Denied", "<?= $register_error ?>", "error");</script>
    <?php endif; ?>

    <div class="container max-w-6xl px-6 flex flex-col md:flex-row items-center gap-16">
        
        <div class="md:w-1/2">
            <h2 class="orange-glow font-bold uppercase tracking-[0.4em] text-xs mb-4">Registration Matrix</h2>
            <h1 class="text-6xl md:text-8xl font-black bright-text leading-none scatter-text mb-6">
                CREATE<br>ACCESS.
            </h1>
            <p class="text-gray-400 text-lg font-light leading-relaxed scatter-text max-w-sm">
                Generating secure salted credentials for manufacturing infrastructure. 
                <span class="text-white font-bold italic">Authorized Personnel Only.</span>
            </p>
        </div>

        <div class="md:w-1/2 w-full">
            <div class="login-card p-8 md:p-12">
                <h3 class="text-2xl font-bold mb-6 bright-text tracking-tighter">NEW CREDENTIALS</h3>
                
                <form action="register.php" method="POST" class="space-y-4">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="text-[10px] text-gray-500 uppercase tracking-widest mb-1 block">Legal Name</label>
                            <input type="text" name="user_name" class="w-full input-field" placeholder="Full Name" required>
                        </div>
                        <div>
                            <label class="text-[10px] text-gray-500 uppercase tracking-widest mb-1 block">Security ID (Email)</label>
                            <input type="email" name="email" class="w-full input-field" placeholder="id@shreeunnati.com" required>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="text-[10px] text-gray-500 uppercase tracking-widest mb-1 block">Access Level (Type)</label>
                            <select name="user_type" class="w-full input-field uppercase tracking-widest font-bold text-[11px] cursor-pointer" required>
                                <option value="Admin">Administrator</option>
                                <option value="Store">Store Manager</option>
                                <option value="Vendor">Vendor Portal</option>
                                <option value="Factory">Factory Unit</option>
                            </select>
                        </div>
                        <div>
                            <label class="text-[10px] text-gray-500 uppercase tracking-widest mb-1 block">Command Role (Roll)</label>
                            <input type="text" name="user_roll" class="w-full input-field" placeholder="Admin/Manager/Editor" required>
                        </div>
                    </div>

                    <div>
                        <label class="text-[10px] text-gray-500 uppercase tracking-widest mb-1 block">Encryption Key (Password)</label>
                        <input type="password" name="password" class="w-full input-field" placeholder="••••••••" required>
                    </div>

                    <div class="pt-2">
                        <button type="submit" name="submit" class="btn-submit">
                            Register Identity
                        </button>
                    </div>

                    <div class="text-center pt-2">
                        <a href="login.php" class="text-[10px] text-gray-500 hover:text-orange-500 font-bold uppercase tracking-widest transition">
                            Back to Secure Terminal
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        document.querySelectorAll('.scatter-text').forEach(el => {
            const text = el.innerText;
            el.innerHTML = text.split('').map(char => `<span class="char">${char === ' ' ? '&nbsp;' : char}</span>`).join('');
        });

        const spotlight = document.getElementById('spotlight');
        const chars = document.querySelectorAll('.char');

        document.addEventListener('mousemove', (e) => {
            spotlight.style.left = e.clientX + 'px';
            spotlight.style.top = e.clientY + 'px';

            chars.forEach(char => {
                const rect = char.getBoundingClientRect();
                const charX = rect.left + rect.width / 2;
                const charY = rect.top + rect.height / 2;
                const distX = e.clientX - charX;
                const distY = e.clientY - charY;
                const distance = Math.sqrt(distX * distX + distY * distY);

                if (distance < 100) {
                    const angle = Math.atan2(distY, distX);
                    const force = (100 - distance) / 10;
                    const moveX = Math.cos(angle) * force * -1;
                    const moveY = Math.sin(angle) * force * -1;
                    char.style.transform = `translate(${moveX}px, ${moveY}px)`;
                    char.style.color = '#ff6600';
                } else {
                    char.style.transform = `translate(0, 0)`;
                    char.style.color = '';
                }
            });
        });
    </script>
</body>
</html>
