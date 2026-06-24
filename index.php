<?php
$company = "SHREE UNNATI";
$current_year = date("Y");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $company; ?> | Luxury Industrial Wires</title>
    
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;900&display=swap" rel="stylesheet">

    <style>
        :root {
            --orange: #ff6600;
            --black: #050505;
        }

        body {
            background-color: var(--black);
            color: #ffffff;
            font-family: 'Inter', sans-serif;
            overflow-x: hidden;
            cursor: none; /* Custom cursor use karenge */
        }

        /* --- CUSTOM CURSOR LIGHT --- */
        #magic-cursor {
            position: fixed;
            width: 300px; height: 300px;
            background: radial-gradient(circle, rgba(255, 102, 0, 0.15) 0%, rgba(0,0,0,0) 70%);
            border-radius: 50%;
            pointer-events: none;
            z-index: 9999;
            transform: translate(-50%, -50%);
            transition: width 0.3s, height 0.3s;
        }

        /* --- LOGO REVEAL BOX --- */
        .reveal-container {
            position: relative;
            width: 100%;
            height: 300px;
            background: #000;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            border: 1px solid rgba(255,255,255,0.03);
            margin: 50px 0;
        }

        .reveal-text {
            font-size: 8vw;
            font-weight: 900;
            color: #111; /* Default hidden color */
            text-transform: uppercase;
            letter-spacing: 1rem;
            user-select: none;
            position: relative;
        }

        /* Light effect inside the box */
        .reveal-container::before {
            content: '';
            position: absolute;
            top: var(--y);
            left: var(--x);
            width: 250px;
            height: 250px;
            background: radial-gradient(circle, rgba(255, 102, 0, 0.6) 0%, rgba(255, 102, 0, 0) 70%);
            transform: translate(-50%, -50%);
            pointer-events: none;
            z-index: 2;
        }

        .masked-content {
            position: absolute;
            color: var(--orange);
            font-size: 8vw;
            font-weight: 900;
            letter-spacing: 1rem;
            clip-path: circle(100px at var(--x) var(--y));
            z-index: 3;
            transition: clip-path 0.1s ease-out;
        }

        /* --- CHARACTER SCATTER --- */
        .char {
            display: inline-block;
            transition: transform 0.2s ease-out;
            will-change: transform;
        }

        .bg-wires {
            position: fixed; top: 0; right: 10%; width: 1px; height: 100%;
            background: linear-gradient(to bottom, transparent, var(--orange), transparent);
            opacity: 0.1; z-index: -1;
        }
    </style>
</head>
<body>

    <div id="magic-cursor"></div>
    <div class="bg-wires"></div>

    <nav class="flex justify-between items-center px-10 py-10 sticky top-0 z-50">
        <div class="text-xl font-black tracking-tighter scatter-text">
            SHREE UNNATI
        </div>
        <a href="login.php" class="border border-orange-600 text-orange-600 px-8 py-2 text-[10px] font-bold uppercase tracking-widest rounded-full hover:bg-orange-600 hover:text-black transition-all">
            Portal Login
        </a>
    </nav>

    <section class="min-h-[70vh] flex flex-col justify-center px-10 md:px-24">
        <h1 class="text-5xl md:text-8xl font-black leading-none tracking-tighter scatter-text">
            CONDUCTING POWER<br>
            <span class="text-orange-600">WITH PRECISION.</span>
        </h1>
        <p class="max-w-xl text-gray-600 mt-8 text-lg font-light scatter-text">
            High-tension electrical solutions designed for modern infrastructure.
        </p>
    </section>

    <div class="reveal-container" id="reveal-box">
        <div class="reveal-text"><?php echo $company; ?></div>
        <div class="masked-content"><?php echo $company; ?></div>
    </div>

    <section class="py-20 px-10 md:px-24">
        <div class="grid md:grid-cols-3 gap-10">
            <div class="p-10 bg-[#0a0a0a] border border-white/5 hover:border-orange-600/30 transition-all">
                <h3 class="text-xl font-bold mb-4 scatter-text">Copper Strands</h3>
                <p class="text-sm text-gray-500 font-light">99.9% Pure Electrolytic Grade.</p>
            </div>
            <div class="p-10 bg-[#0a0a0a] border border-white/5 hover:border-orange-600/30 transition-all">
                <h3 class="text-xl font-bold mb-4 scatter-text">High Tension</h3>
                <p class="text-sm text-gray-500 font-light">Engineered for city-wide grids.</p>
            </div>
            <div class="p-10 bg-[#0a0a0a] border border-white/5 hover:border-orange-600/30 transition-all">
                <h3 class="text-xl font-bold mb-4 scatter-text">Legacy Wire</h3>
                <p class="text-sm text-gray-500 font-light">Established quality since 1984.</p>
            </div>
        </div>
    </section>

    <script>
        // 1. Wrap each letter in a span for scattering
        document.querySelectorAll('.scatter-text').forEach(el => {
            const text = el.innerText;
            el.innerHTML = text.split('').map(char => `<span class="char">${char === ' ' ? '&nbsp;' : char}</span>`).join('');
        });

        const cursor = document.getElementById('magic-cursor');
        const revealBox = document.getElementById('reveal-box');
        const chars = document.querySelectorAll('.char');

        document.addEventListener('mousemove', (e) => {
            const x = e.clientX;
            const y = e.clientY;

            // Cursor movement
            cursor.style.left = x + 'px';
            cursor.style.top = y + 'px';

            // Reveal Box Logic
            const boxRect = revealBox.getBoundingClientRect();
            const relX = x - boxRect.left;
            const relY = y - boxRect.top;
            revealBox.style.setProperty('--x', relX + 'px');
            revealBox.style.setProperty('--y', relY + 'px');

            // Character Scattering Logic
            chars.forEach(char => {
                const rect = char.getBoundingClientRect();
                const charX = rect.left + rect.width / 2;
                const charY = rect.top + rect.height / 2;

                const distX = x - charX;
                const distY = y - charY;
                const distance = Math.sqrt(distX * distX + distY * distY);

                if (distance < 100) {
                    const angle = Math.atan2(distY, distX);
                    const force = (100 - distance) / 2; // Power of scattering
                    const moveX = Math.cos(angle) * force * -1;
                    const moveY = Math.sin(angle) * force * -1;
                    char.style.transform = `translate(${moveX}px, ${moveY}px) rotate(${force}deg)`;
                    char.style.color = '#ff6600'; // Change letter color on hover
                } else {
                    char.style.transform = `translate(0, 0) rotate(0deg)`;
                    char.style.color = ''; // Reset
                }
            });
        });
    </script>
</body>
</html>