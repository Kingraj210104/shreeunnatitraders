<?php
session_start();
include './_conn.php';

if (isset($_SESSION["uid"]) && isset($_SESSION["user_type"]) && isset($_SESSION["session_id"])) {
    header("location:./Dashboard/index.php");
    exit;
}

if (isset($_POST['submit'])) {
    $pass = $_POST['password'];
    $user_type = $_POST['user_type'];
    $uniq_id = $_POST['email'];

    $sql = "SELECT * FROM users WHERE email = '$uniq_id' AND user_type = '$user_type';";
    $result = $conn->query($sql);

    if ($row = $result->fetch_assoc()) {
        $salt = $row['salt'];
        $saltedPW = $pass . $salt;
        $hashedPW = hash('sha256', $saltedPW);

        if ($hashedPW == $row['password']) {
            $session_id = bin2hex(random_bytes(12));
            $_SESSION["user_type"] = $row['user_type'];
            $_SESSION["uid"] = $row['email'];
            $_SESSION["user_name"] = $row['user_name'];
            $_SESSION["session_id"] = $session_id;

            if (isset($_POST['remember'])) {
                setcookie("remember_email", $uniq_id, time() + (86400 * 30), "/");
                setcookie("remember_pass", $pass, time() + (86400 * 30), "/");
                setcookie("remember_type", $user_type, time() + (86400 * 30), "/");
            }
            header("Location:./Dashboard/");
            exit;
        } else {
            $_SESSION["uid_error"] = true;
        }
    } else {
        $_SESSION["uid_error"] = true;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Secure Login | Shree Unnati</title>
    
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/sweetalert@2.1.2/dist/sweetalert.min.js"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;700;900&display=swap" rel="stylesheet">

    <style>
        :root { --orange: #ff6600; --black: #000000; }
        body { background: var(--black); color: #fff; font-family: 'Inter', sans-serif; overflow: hidden; }

        /* --- BACKGROUND GLOW --- */
        .bg-glow {
            position: fixed; top: 50%; left: 50%; width: 600px; height: 600px;
            background: radial-gradient(circle, rgba(255, 102, 0, 0.08) 0%, rgba(0,0,0,0) 70%);
            transform: translate(-50%, -50%); z-index: -1;
        }

        /* --- VISIBLE TEXT --- */
        .bright-text { color: #ffffff; text-shadow: 0 0 10px rgba(255,255,255,0.2); }
        .orange-glow { color: var(--orange); text-shadow: 0 0 15px rgba(255, 102, 0, 0.5); }

        /* --- LUXURY LOGIN BOX --- */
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

        /* --- CHARACTER EFFECT --- */
        .char { display: inline-block; transition: 0.1s linear; pointer-events: none; }

        /* --- INPUTS --- */
        .input-field {
            background: #111; border: 1px solid #222; color: #fff;
            padding: 15px; border-radius: 4px; transition: 0.3s;
        }
        .input-field:focus { border-color: var(--orange); box-shadow: 0 0 10px rgba(255,102,0,0.2); outline: none; }

        .btn-submit {
            background: var(--orange); color: #000; font-weight: 900;
            padding: 18px; text-transform: uppercase; letter-spacing: 2px;
            transition: 0.4s; border: none; width: 100%;
        }
        .btn-submit:hover { letter-spacing: 4px; box-shadow: 0 0 30px var(--orange); }

        /* Custom Cursor Spotlight */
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

    <?php if (isset($_SESSION["uid_error"])): ?>
        <script>swal("Login Failed", "Invalid Credentials", "error");</script>
        <?php unset($_SESSION["uid_error"]); ?>
    <?php endif; ?>

    <div class="container max-w-6xl px-6 flex flex-col md:flex-row items-center gap-16">
        
        <div class="md:w-1/2">
            <h2 class="orange-glow font-bold uppercase tracking-[0.4em] text-xs mb-4">Industrial Portal</h2>
            <h1 class="text-6xl md:text-8xl font-black bright-text leading-none scatter-text mb-6">
                SHREE<br>UNNATI.
            </h1>
            <p class="text-gray-400 text-lg font-light leading-relaxed scatter-text max-w-sm">
                Establishing secure connection to manufacturing core. 
                <span class="text-white font-bold italic">Engineering Excellence.</span>
            </p>
        </div>

        <div class="md:w-1/2 w-full">
            <div class="login-card p-10 md:p-14">
                <h3 class="text-2xl font-bold mb-8 bright-text tracking-tighter">AUTHENTICATION</h3>
                
                <form action="login.php" method="POST" class="space-y-6">
                    <div>
                        <label class="text-[10px] text-gray-500 uppercase tracking-widest mb-2 block">Access Level</label>
                        <select name="user_type" class="w-full input-field uppercase tracking-widest font-bold text-[11px] cursor-pointer">
                            <option value="Admin" <?= ($_COOKIE['remember_type'] ?? '') == 'Admin' ? 'selected' : '' ?>>Administrator</option>
                            <option value="Store" <?= ($_COOKIE['remember_type'] ?? '') == 'Store' ? 'selected' : '' ?>>Store Manager</option>
                            <option value="Vendor" <?= ($_COOKIE['remember_type'] ?? '') == 'Vendor' ? 'selected' : '' ?>>Vendor Portal</option>
                            <option value="Factory" <?= ($_COOKIE['remember_type'] ?? '') == 'Factory' ? 'selected' : '' ?>>Factory Unit</option>
                        </select>
                    </div>

                    <div>
                        <label class="text-[10px] text-gray-500 uppercase tracking-widest mb-2 block">System Email</label>
                        <input type="email" name="email" class="w-full input-field" placeholder="id@shreeunnati.com" 
                        value="<?= $_COOKIE['remember_email'] ?? '' ?>" required>
                    </div>

                    <div>
                        <label class="text-[10px] text-gray-500 uppercase tracking-widest mb-2 block">Secure Password</label>
                        <input type="password" name="password" class="w-full input-field" placeholder="••••••••" 
                        value="<?= $_COOKIE['remember_pass'] ?? '' ?>" required>
                    </div>

                    <div class="flex justify-between items-center text-[10px] font-bold uppercase tracking-widest">
                        <label class="flex items-center gap-2 cursor-pointer text-gray-400 hover:text-white transition">
                            <input type="checkbox" name="remember" class="accent-[#ff6600]" <?= isset($_COOKIE['remember_email']) ? 'checked' : '' ?>> Remember Me
                        </label>
                        <div class="flex gap-4">
                            <!-- <a href="./forgotpass.php" class="text-orange-600 hover:underline">Reset Secret</a> -->
                        </div>
                    </div>

                    <button type="submit" name="submit" class="btn-submit">
                        Launch Dashboard
                    </button>
                </form>
            </div>
        </div>
    </div>

    <script>
        // Character Split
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
                    const force = (100 - distance) / 10; // Controlled Shiver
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