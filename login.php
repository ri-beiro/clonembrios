<?php
/**
 * login.php — MBEscala V2.6
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/auth/db_session.php';

// SECURITY: cookies de sessão com HttpOnly + Secure + SameSite
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

// Modo de teste sem login: vai direto para o sistema.
mbLoginAutomatico();

if (!empty($_SESSION['sigla_cd'])) {
    header('Location: index.php');
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$erro     = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $erro = 'Sessão inválida. Atualize a página e tente novamente.';
    } else {
        $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
        $senha    = is_string($_POST['senha'] ?? null) ? $_POST['senha'] : '';
        $cdInput  = $_POST['sigla_cd'] ?? '';

        if (empty($username) || empty($senha)) {
            $erro = 'Preencha usuário e senha.';
        } elseif (!is_string($cdInput)) {
            $erro = 'CD inválido. Atualize a página e selecione um CD.';
        } elseif (preg_match('/\A.{1,60}\z/us', $username) !== 1) {
            $erro = 'Usuário ou senha inválidos.';
        } elseif (strlen($senha) < 8) {
            $erro = 'A senha deve ter no mínimo 8 caracteres.';
        } else {
        try {
            require_once __DIR__ . '/api/config/Database.php';
            $db = new Database();
            $pdo = $db->getConnection();

            $ip = $_SERVER['REMOTE_ADDR'];
            $maxTentativas = 5;
            $bloqueioMinutos = 15;
            
            // A estrutura pertence à migration explícita. O usuário da aplicação
            // precisa somente de DML; autenticar não deve exigir permissão CREATE.

            // Limpa tentativas antigas expiradas
            $pdo->exec("DELETE FROM login_attempts WHERE ultimo_erro < DATE_SUB(NOW(), INTERVAL {$bloqueioMinutos} MINUTE)");

            // SECURITY: Rate limit global por IP (20 tentativas por 15 min, qualquer username)
            $stmtIpTotal = $pdo->prepare("SELECT SUM(tentativas) FROM login_attempts WHERE ip = ?");
            $stmtIpTotal->execute([$ip]);
            $totalIp = intval($stmtIpTotal->fetchColumn());
            $dummyHash = '$2y$10$nOUIs54pnST4BrVcQBRW3.r5f47XoJbZ64Jc.vN8kR3vH3Hh5n4i6';
            if ($totalIp >= 20) {
                // SECURITY: timing equalization mesmo em bloqueio
                password_verify('dummy', $dummyHash);
                $erro = "Muitas tentativas. Tente novamente em {$bloqueioMinutos} minutos.";
            } else {
            $stmtChk = $pdo->prepare("SELECT tentativas FROM login_attempts WHERE ip = ? AND username = ?");
            $stmtChk->execute([$ip, $username]);
            $attempts = $stmtChk->fetchColumn();

            if ($attempts >= $maxTentativas) {
                // SECURITY: timing equalization mesmo em bloqueio
                password_verify('dummy', $dummyHash);
                $erro = "Muitas tentativas falhas. Tente novamente em $bloqueioMinutos minutos.";
            } else {
                $stmt = $pdo->prepare("SELECT id, username, password_hash, sigla_cd, perfil_acesso, is_superadmin FROM usuarios_mbescala WHERE username = ? LIMIT 1");
                $stmt->execute([$username]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                // SECURITY: timing equalization — bcrypt roda mesmo se usuário não existir
                $hashRef = $user ? $user['password_hash'] : $dummyHash;
                $senhaValida = password_verify($senha, $hashRef) && $user;

                if ($senhaValida) {
                    // Limpa histórico ao logar com sucesso
                    $pdo->prepare("DELETE FROM login_attempts WHERE ip = ? AND username = ?")->execute([$ip, $username]);
                    
                    session_regenerate_id(true);
                    $_SESSION['user_id']       = $user['id'];
                    $_SESSION['username']      = $user['username'];
                    
                    $is_superadmin = !empty($user['is_superadmin']);
                    $cd_solicitado = strtoupper(trim($cdInput));
                    if ($is_superadmin) {
                        $allCds = require __DIR__ . '/api/../config_cds.php';
                        $_SESSION['cds_permitidos'] = $allCds;
                        $_SESSION['sigla_cd'] = (!empty($cd_solicitado) && in_array($cd_solicitado, $allCds, true)) ? $cd_solicitado : $allCds[0];
                    } else {
                        $cds = array_filter(array_map('trim', explode(',', $user['sigla_cd'])));
                        $cdsPermitidos = empty($cds) ? ['CDFT'] : array_values($cds);
                        $_SESSION['cds_permitidos'] = $cdsPermitidos;
                        $_SESSION['sigla_cd'] = (!empty($cd_solicitado) && in_array($cd_solicitado, $cdsPermitidos, true)) ? $cd_solicitado : $cdsPermitidos[0];
                    }
                    
                    $_SESSION['perfil_acesso']  = $user['perfil_acesso'];
                    $_SESSION['is_superadmin']  = $is_superadmin;
                    $_SESSION['last_activity']  = time();
                    header('Location: index.php');
                    exit();
                } else {
                    // Registra a tentativa falha
                    $pdo->prepare("INSERT INTO login_attempts (ip, username, tentativas, ultimo_erro) VALUES (?, ?, 1, NOW()) ON DUPLICATE KEY UPDATE tentativas = tentativas + 1, ultimo_erro = NOW()")->execute([$ip, $username]);
                    $erro = 'Usuário ou senha inválidos.';
                }
            }
            } // fim rate limit global por IP
        } catch (PDOException $e) {
            error_log('[MBEscala] Login DB error: ' . $e->getMessage());
            $erro = 'Não foi possível acessar o sistema neste momento. Tente novamente.';
        } catch (Exception $e) {
            error_log('[MBEscala] Login error: ' . $e->getMessage());
            $erro = 'Ocorreu um erro interno. Tente novamente.';
        }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login · MBEscala</title>
    <meta name="description" content="MBEscala — Gestão inteligente de escalas, motoristas e operação em um só lugar.">
    <meta name="theme-color" content="#07111f">
    <link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>🚛</text></svg>">
    <link rel="stylesheet" href="css/all.min.css">
    <link rel="stylesheet" href="css/login.css?v=2.0">
    <script src="js/three.min.js"></script>
</head>
<body>
    <div class="login-scene" id="loginScene" aria-hidden="true">
        <canvas id="loginCanvas"></canvas>
    </div>

    <main class="login-center-wrapper">
        <div class="login-card" id="loginCard">
            <!-- Coluna Esquerda: Branding MB -->
            <section class="login-brand-panel" aria-label="Identidade MBEscala">
                <div class="login-brand-top">
                    <div class="login-brand-mark" aria-hidden="true">MB</div>
                    <p class="login-kicker">MB · OPERAÇÃO</p>
                    <h1 class="login-brand-title">MB<span>Escala</span></h1>
                    <p class="login-brand-desc">Gestão inteligente de escalas, motoristas e operação em um só lugar.</p>
                </div>
                <div class="login-signal" aria-hidden="true">
                    <div class="login-signal-dots">
                        <span></span>
                        <span></span>
                        <span></span>
                    </div>
                    <small>Operação conectada</small>
                </div>
            </section>

            <!-- Coluna Direita: Formulário de Login -->
            <section class="login-form-panel" aria-label="Acesso ao Sistema">
                <div class="login-heading">
                    <p class="eyebrow">ACESSO CORPORATIVO</p>
                    <h2>Entrar no sistema</h2>
                    <p class="muted">Use suas credenciais para acessar a operação.</p>
                </div>

                <?php if (!empty($erro)): ?>
                <div class="login-alert error" role="alert" aria-live="polite">
                    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                    <span><?php echo htmlspecialchars($erro, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <?php endif; ?>

                <form id="loginForm" method="POST" action="login.php" autocomplete="on">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    
                    <div class="form-field">
                        <label for="username">Usuário</label>
                        <input class="form-control" type="text" id="username" name="username" value="<?php echo htmlspecialchars($username, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Digite seu usuário" required autofocus autocomplete="username" maxlength="60">
                    </div>

                    <div class="form-field password-field">
                        <label for="senha">Senha</label>
                        <div class="password-control">
                            <input class="form-control" type="password" id="senha" name="senha" placeholder="••••••••" required autocomplete="current-password" maxlength="128">
                            <button type="button" class="password-toggle" id="pwToggle" aria-controls="senha" aria-label="Mostrar senha">Mostrar</button>
                        </div>
                    </div>

                    <button type="submit" class="login-button" id="loginBtn">
                        <span class="btn-text">Entrar</span>
                    </button>
                </form>

                <footer class="login-footer">
                    <span>Ambiente seguro MBEscala</span>
                    <span class="version-tag">v3.0</span>
                </footer>
            </section>
        </div>
    </main>

    <div class="login-watermark">© JRios</div>

    <script>
    (function () {
        'use strict';

        // 1. Mostrar / Ocultar Senha
        const pwdInput = document.getElementById('senha');
        const pwToggle = document.getElementById('pwToggle');
        if (pwdInput && pwToggle) {
            pwToggle.addEventListener('click', function () {
                const isVisible = pwdInput.type === 'text';
                pwdInput.type = isVisible ? 'password' : 'text';
                pwToggle.textContent = isVisible ? 'Mostrar' : 'Ocultar';
                pwToggle.setAttribute('aria-label', isVisible ? 'Mostrar senha' : 'Ocultar senha');
            });
        }

        // 2. Feedback ao Submeter Formulário
        const loginForm = document.getElementById('loginForm');
        const loginBtn = document.getElementById('loginBtn');
        if (loginForm && loginBtn) {
            loginForm.addEventListener('submit', function () {
                loginBtn.disabled = true;
                const txt = loginBtn.querySelector('.btn-text');
                if (txt) {
                    txt.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin" style="margin-right:6px"></i> Entrando...';
                }
            });
        }

        // 3. Fundo Animado com Partículas WebGL (Three.js)
        const canvas = document.getElementById('loginCanvas');
        if (!canvas || !window.THREE) {
            return;
        }

        const CONFIG = {
            cursor: { radius: 0.065, strength: 2.8, dragFactor: 0.015 },
            halo: {
                outerOscFrequency: 2.4,
                outerOscAmplitude: 0.72,
                radiusBase: 2.4,
                radiusAmplitude: 0.48,
                shapeAmplitude: 0.70,
                rimWidth: 1.8,
                outerStartOffset: 0.4,
                outerEndOffset: 2.2,
                scaleX: 1.3,
                scaleY: 1.0
            },
            particles: {
                baseSize: 0.018,
                activeSize: 0.046,
                blobScaleX: 1.0,
                blobScaleY: 0.6,
                rotationSpeed: 0.09,
                rotationJitter: 0.18,
                cursorFollowStrength: 1.0,
                oscillationFactor: 1.0,
                colorBase: '#07111f',
                colorOne: '#0f6cbd',
                colorTwo: '#2563eb',
                colorThree: '#b6d52f'
            }
        };

        const vertexShader = `
            uniform float uTime;
            uniform vec2 uMouse;
            uniform float uOuterOscFrequency;
            uniform float uOuterOscAmplitude;
            uniform float uHaloRadiusBase;
            uniform float uHaloRadiusAmplitude;
            uniform float uHaloShapeAmplitude;
            uniform float uHaloRimWidth;
            uniform float uHaloOuterStartOffset;
            uniform float uHaloOuterEndOffset;
            uniform float uHaloScaleX;
            uniform float uHaloScaleY;
            uniform float uParticleBaseSize;
            uniform float uParticleActiveSize;
            uniform float uBlobScaleX;
            uniform float uBlobScaleY;
            uniform float uParticleRotationSpeed;
            uniform float uParticleRotationJitter;
            uniform float uParticleOscillationFactor;
            varying vec2 vUv;
            varying float vSize;
            varying vec2 vPos;
            attribute vec3 aOffset;
            attribute float aRandom;

            float hash(vec2 p) {
                return fract(sin(dot(p, vec2(12.9898, 78.233))) * 43758.5453);
            }
            float noise(vec2 p) {
                vec2 i = floor(p);
                vec2 f = fract(p);
                f = f * f * (3.0 - 2.0 * f);
                float a = hash(i);
                float b = hash(i + vec2(1.0, 0.0));
                float c = hash(i + vec2(0.0, 1.0));
                float d = hash(i + vec2(1.0, 1.0));
                return mix(mix(a, b, f.x), mix(c, d, f.x), f.y);
            }

            void main() {
                vUv = uv;
                vec3 pos = aOffset;
                float driftSpeed = uTime * 0.15;
                float dx = sin(driftSpeed + pos.y * 0.5) + sin(driftSpeed * 0.5 + pos.y * 2.0);
                float dy = cos(driftSpeed + pos.x * 0.5) + cos(driftSpeed * 0.5 + pos.x * 2.0);
                pos.x += dx * 0.25;
                pos.y += dy * 0.25;

                vec2 relToMouse = pos.xy - uMouse;
                vec2 haloScale = max(vec2(uHaloScaleX, uHaloScaleY), vec2(0.0001));
                float distFromMouse = length(relToMouse / haloScale);
                vec2 dirToMouse = normalize(relToMouse + vec2(0.0001, 0.0));
                float shapeFactor = noise(dirToMouse * 2.0 + vec2(0.0, uTime * 0.1));
                float breathCycle = sin(uTime * 0.8);
                float baseRadius = uHaloRadiusBase + breathCycle * uHaloRadiusAmplitude;
                float currentRadius = baseRadius + (shapeFactor * uHaloShapeAmplitude);
                float dist = distFromMouse;
                float rimInfluence = smoothstep(uHaloRimWidth, 0.0, abs(dist - currentRadius));
                vec2 pushDir = normalize(relToMouse + vec2(0.0001, 0.0));
                float pushAmt = (breathCycle * 0.5 + 0.5) * 0.5;
                pos.xy += pushDir * pushAmt * rimInfluence;
                pos.z += rimInfluence * 0.3 * sin(uTime);

                float outerInfluence = smoothstep(baseRadius + uHaloOuterStartOffset, baseRadius + uHaloOuterEndOffset, dist);
                float outerOsc = sin(uTime * uOuterOscFrequency + pos.x * 0.6 + pos.y * 0.6);
                pos.xy += normalize(relToMouse + vec2(0.0001, 0.0)) * outerOsc * uOuterOscAmplitude * outerInfluence;

                float bSize = uParticleBaseSize + (sin(uTime + pos.x) * 0.003);
                float currentScale = bSize + (rimInfluence * uParticleActiveSize);
                float stretch = rimInfluence * 0.02;
                vec3 transformed = position;
                transformed.x *= (currentScale + stretch) * uBlobScaleX;
                transformed.y *= currentScale * uBlobScaleY;
                vSize = rimInfluence;
                vPos = pos.xy;

                float dirLen = max(length(relToMouse), 0.0001);
                vec2 dir = relToMouse / dirLen;
                float oscPhase = aRandom * 6.28318530718;
                float osc = 0.5 + 0.5 * sin(uTime * (0.25 + uParticleOscillationFactor * 0.35) + oscPhase);
                float speedScale = mix(0.55, 1.35, osc) * (0.8 + uParticleOscillationFactor * 0.2);
                float jitterScale = mix(0.7, 1.45, osc) * (0.85 + uParticleOscillationFactor * 0.15);
                float jitter = sin(uTime * uParticleRotationSpeed * speedScale + pos.x * 0.35 + pos.y * 0.35) * (uParticleRotationJitter * jitterScale);
                vec2 perp = vec2(-dir.y, dir.x);
                vec2 jitteredDir = normalize(dir + perp * jitter);
                mat2 rot = mat2(jitteredDir.x, jitteredDir.y, -jitteredDir.y, jitteredDir.x);
                transformed.xy = rot * transformed.xy;

                gl_Position = projectionMatrix * modelViewMatrix * vec4(pos + transformed, 1.0);
            }
        `;

        const fragmentShader = `
            uniform float uTime;
            uniform vec3 uParticleColorBase;
            uniform vec3 uParticleColorOne;
            uniform vec3 uParticleColorTwo;
            uniform vec3 uParticleColorThree;
            varying vec2 vUv;
            varying float vSize;
            varying vec2 vPos;

            void main() {
                vec2 center = vec2(0.5);
                vec2 pos = abs(vUv - center) * 2.0;
                float d = pow(pow(pos.x, 2.6) + pow(pos.y, 2.6), 1.0 / 2.6);
                float alpha = 1.0 - smoothstep(0.8, 1.0, d);
                if (alpha < 0.01) discard;

                vec3 black = uParticleColorBase;
                vec3 cBlue = uParticleColorOne;
                vec3 cDeepBlue = uParticleColorTwo;
                vec3 cLime = uParticleColorThree;
                float t = uTime * 1.2;
                float p1 = sin(vPos.x * 0.8 + t);
                float p2 = sin(vPos.y * 0.8 + t * 0.8 + p1);
                vec3 activeColor = mix(cBlue, cDeepBlue, p1 * 0.5 + 0.5);
                activeColor = mix(activeColor, cLime, p2 * 0.5 + 0.5);
                vec3 finalColor = mix(black, activeColor, smoothstep(0.08, 0.75, vSize));
                float finalAlpha = alpha * mix(0.45, 0.95, vSize);
                gl_FragColor = vec4(finalColor, finalAlpha);
            }
        `;

        let renderer, scene, camera, mesh, uniforms, animationFrame = 0, hovering = true;
        const mouseTarget = { x: 0, y: 0 };
        const mouseCurrent = new THREE.Vector2(0, 0);
        const clock = new THREE.Clock();

        const failGracefully = function (err) {
            console.warn('[MBEscala] WebGL particle fallback ativado:', err);
            const target = canvas.parentElement || canvas;
            target.classList.add('login-canvas-fallback');
        };

        function getViewportSize() {
            const vFov = (camera.fov * Math.PI) / 180;
            const h = 2 * Math.tan(vFov / 2) * camera.position.z;
            return { width: h * camera.aspect, height: h };
        }

        const resize = function () {
            if (!renderer || !camera) return;
            const width = window.innerWidth;
            const height = window.innerHeight;
            camera.aspect = width / height;
            camera.updateProjectionMatrix();
            renderer.setSize(width, height, false);
            renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
        };

        const onPointerMove = function (e) {
            hovering = true;
            const width = window.innerWidth || 1;
            const height = window.innerHeight || 1;
            const ndcX = (e.clientX / width) * 2 - 1;
            const ndcY = -(e.clientY / height) * 2 + 1;
            const vp = getViewportSize();
            const t = performance.now() / 1000;
            const jr = Math.min(vp.width, vp.height) * CONFIG.cursor.radius;
            const jx = (Math.sin(t * 0.35) + Math.sin(t * 0.77 + 1.2)) * 0.5;
            const jy = (Math.cos(t * 0.31) + Math.sin(t * 0.63 + 2.4)) * 0.5;
            mouseTarget.x = ((ndcX * vp.width) / 2 + jx * jr * CONFIG.cursor.strength) * CONFIG.particles.cursorFollowStrength;
            mouseTarget.y = ((ndcY * vp.height) / 2 + jy * jr * CONFIG.cursor.strength) * CONFIG.particles.cursorFollowStrength;
        };

        try {
            renderer = new THREE.WebGLRenderer({
                canvas: canvas,
                alpha: true,
                antialias: true,
                powerPreference: 'high-performance'
            });
            renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
            renderer.setSize(window.innerWidth, window.innerHeight, false);

            scene = new THREE.Scene();
            scene.background = null;

            camera = new THREE.PerspectiveCamera(75, window.innerWidth / window.innerHeight, 0.1, 100);
            camera.position.z = 3.6;

            const countX = 100;
            const countY = 55;
            const count = countX * countY;

            const geometry = new THREE.PlaneGeometry(1, 1);

            uniforms = {
                uTime: { value: 0 },
                uMouse: { value: new THREE.Vector2(0, 0) },
                uOuterOscFrequency: { value: CONFIG.halo.outerOscFrequency },
                uOuterOscAmplitude: { value: CONFIG.halo.outerOscAmplitude },
                uHaloRadiusBase: { value: CONFIG.halo.radiusBase },
                uHaloRadiusAmplitude: { value: CONFIG.halo.radiusAmplitude },
                uHaloShapeAmplitude: { value: CONFIG.halo.shapeAmplitude },
                uHaloRimWidth: { value: CONFIG.halo.rimWidth },
                uHaloOuterStartOffset: { value: CONFIG.halo.outerStartOffset },
                uHaloOuterEndOffset: { value: CONFIG.halo.outerEndOffset },
                uHaloScaleX: { value: CONFIG.halo.scaleX },
                uHaloScaleY: { value: CONFIG.halo.scaleY },
                uParticleBaseSize: { value: CONFIG.particles.baseSize },
                uParticleActiveSize: { value: CONFIG.particles.activeSize },
                uBlobScaleX: { value: CONFIG.particles.blobScaleX },
                uBlobScaleY: { value: CONFIG.particles.blobScaleY },
                uParticleRotationSpeed: { value: CONFIG.particles.rotationSpeed },
                uParticleRotationJitter: { value: CONFIG.particles.rotationJitter },
                uParticleOscillationFactor: { value: CONFIG.particles.oscillationFactor },
                uParticleColorBase: { value: new THREE.Color(CONFIG.particles.colorBase) },
                uParticleColorOne: { value: new THREE.Color(CONFIG.particles.colorOne) },
                uParticleColorTwo: { value: new THREE.Color(CONFIG.particles.colorTwo) },
                uParticleColorThree: { value: new THREE.Color(CONFIG.particles.colorThree) }
            };

            const material = new THREE.ShaderMaterial({
                uniforms: uniforms,
                vertexShader: vertexShader,
                fragmentShader: fragmentShader,
                transparent: true,
                depthWrite: false
            });

            const offsets = new Float32Array(count * 3);
            const randoms = new Float32Array(count);
            const gridWidth = 40;
            const gridHeight = 22;
            const jitterAmt = 0.25;

            let idx = 0;
            for (let y = 0; y < countY; y++) {
                for (let x = 0; x < countX; x++) {
                    const u = x / (countX - 1);
                    const v = y / (countY - 1);
                    offsets[idx * 3]     = (u - 0.5) * gridWidth  + (Math.random() - 0.5) * jitterAmt;
                    offsets[idx * 3 + 1] = (v - 0.5) * gridHeight + (Math.random() - 0.5) * jitterAmt;
                    offsets[idx * 3 + 2] = 0;
                    randoms[idx] = Math.random();
                    idx++;
                }
            }

            geometry.setAttribute('aOffset', new THREE.InstancedBufferAttribute(offsets, 3));
            geometry.setAttribute('aRandom', new THREE.InstancedBufferAttribute(randoms, 1));

            mesh = new THREE.InstancedMesh(geometry, material, count);
            mesh.frustumCulled = false;
            scene.add(mesh);

            window.addEventListener('pointermove', onPointerMove, { passive: true });
            document.body.addEventListener('mouseleave', function () { hovering = false; }, { passive: true });
            document.body.addEventListener('mouseenter', function () { hovering = true; }, { passive: true });
            window.addEventListener('resize', resize, { passive: true });

            const prefersReduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            if (prefersReduced) {
                uniforms.uTime.value = 1.2;
                renderer.render(scene, camera);
            } else {
                const animate = function () {
                    animationFrame = window.requestAnimationFrame(animate);
                    uniforms.uTime.value = clock.getElapsedTime();

                    if (hovering) {
                        mouseCurrent.x += (mouseTarget.x - mouseCurrent.x) * CONFIG.cursor.dragFactor;
                        mouseCurrent.y += (mouseTarget.y - mouseCurrent.y) * CONFIG.cursor.dragFactor;
                    }
                    uniforms.uMouse.value.copy(mouseCurrent);

                    renderer.render(scene, camera);
                };
                animate();
            }
        } catch (error) {
            if (animationFrame) window.cancelAnimationFrame(animationFrame);
            failGracefully(error);
        }
    })();
    </script>
</body>
</html>
