<?php
// --- LOAD ROOMS DATABASE ---
$roomsFile = 'rooms.json';
$rooms = [];
if (file_exists($roomsFile)) {
    $rooms = json_decode(file_get_contents($roomsFile), true) ?: [];
}

// --- PRECIOS HOY DESDE BANANADESK (cacheados por día) ---
require_once __DIR__ . '/whatsapp/prices_cache.php';
$todayPrices = hp_today_prices(__DIR__);

// --- SEO ---
$seo = [
    'title'       => 'Hostel in Mendoza City Center | Hostel Plaza, near Plaza Independencia',
    'description' => "Boutique hostel in a heritage house in Mendoza's city center, a 2-minute walk from Plaza Independencia. Free breakfast. Book direct, pay at check-in.",
    'url'         => 'https://hostelplaza.com.ar/',
    'image'       => 'https://cf.bstatic.com/xdata/images/hotel/max1024x768/633284365.jpg?k=fc4866488d6a9f7bb753b918edac964136059bbde98f4e13f80bb63fae7c1d81&o=',
    'schema'      => [
        '@context'    => 'https://schema.org',
        '@type'       => 'Hostel',
        'name'        => 'Hostel Plaza Mendoza',
        'url'         => 'https://hostelplaza.com.ar',
        'telephone'   => '+5492612592729',
        'email'       => 'reservas@hostelplaza.com.ar',
        'image'       => 'https://cf.bstatic.com/xdata/images/hotel/max1024x768/633284365.jpg?k=fc4866488d6a9f7bb753b918edac964136059bbde98f4e13f80bb63fae7c1d81&o=',
        'description' => 'Boutique hostel in a beautifully preserved heritage house in the heart of Mendoza, Argentina. Private rooms and shared dorms, colonial courtyard, wine tours, and Andes adventures.',
        'address'     => [
            '@type'           => 'PostalAddress',
            'streetAddress'   => 'Av. Bartolomé Mitre 1237',
            'addressLocality' => 'Mendoza',
            'addressRegion'   => 'Mendoza',
            'addressCountry'  => 'AR',
        ],
        // Mismo punto que el mapa de la sección "Our Location".
        'geo' => [
            '@type'     => 'GeoCoordinates',
            'latitude'  => -32.8882652,
            'longitude' => -68.8438826,
        ],
        'hasMap'   => 'https://www.google.com/maps/dir/?api=1&destination=-32.8882652,-68.8438826',
        'inLanguage' => ['es', 'en', 'pt'],
        'priceRange'       => '$$',
        'checkinTime'      => '14:00',
        'checkoutTime'     => '11:00',
        'aggregateRating'  => [
            '@type'       => 'AggregateRating',
            'ratingValue' => '9.0',
            'reviewCount' => '276',
            'bestRating'  => '10',
            'worstRating' => '1',
        ],
        'amenityFeature' => [
            ['@type' => 'LocationFeatureSpecification', 'name' => 'Free WiFi',         'value' => true],
            ['@type' => 'LocationFeatureSpecification', 'name' => 'Shared Kitchen',    'value' => true],
            ['@type' => 'LocationFeatureSpecification', 'name' => 'Air Conditioning',  'value' => true],
            ['@type' => 'LocationFeatureSpecification', 'name' => 'Luggage Storage',   'value' => true],
            ['@type' => 'LocationFeatureSpecification', 'name' => 'Colonial Courtyard','value' => true],
            ['@type' => 'LocationFeatureSpecification', 'name' => 'Breakfast',         'value' => true],
        ],
        'sameAs' => [
            'https://www.booking.com/hotel/ar/hostel-plaza-capital.html',
        ],
    ],
];

// --- LOAD PLAZA EVENTS FOR THE HOMEPAGE ---
$plazaEventsFile = 'plaza_events.json';
$plazaEvents = [];
if (file_exists($plazaEventsFile)) {
    $plazaEvents = json_decode(file_get_contents($plazaEventsFile), true) ?: [];
}

// --- COMMON AREAS (living, TV room, cowork, kitchen, patio) ---
require_once __DIR__ . '/_areas.php';
require_once __DIR__ . '/componentes/carrousel.php';
$areas = hp_load_areas(__DIR__ . '/areas.json');

?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth overflow-x-hidden">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include '_seo.php'; ?>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <?php require_once __DIR__ . '/dev_env.php'; if (!hp_is_localhost()): ?><link rel="preload" as="image" href="/hero-img?p=index" fetchpriority="high"><?php endif; ?>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Playfair+Display:ital,wght@0,400;0,600;0,700;1,400&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">

    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        malbec: '#722F37',
                        'malbec-light': '#8C3A44',
                        cream: '#FDFBF7',
                        teal: {
                            DEFAULT: '#1c5457',
                            hover: '#144042'
                        },
                        booking: '#003580'
                    },
                    fontFamily: {
                        serif: ['"Playfair Display"', 'Georgia', 'serif'],
                        sans: ['"Inter"', 'system-ui', '-apple-system', 'sans-serif'],
                    }
                }
            }
        }
    </script>

    <script src="https://unpkg.com/lucide@latest"></script>

    <style>
        /* STRICT OVERFLOW CONTROL */
        html, body {
            overflow-x: hidden;
            width: 100%;
        }

        .glass {
            background: rgba(255, 255, 255, 0.9);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            border-bottom: 1px solid rgba(0, 0, 0, 0.05);
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
        }
        .hero-gradient {
            background: linear-gradient(to bottom, rgba(15, 23, 42, 0.7), rgba(15, 23, 42, 0.3));
        }
        .fade-in {
            animation: fadeIn 1s ease-in forwards;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @keyframes gentleFloat {
            0%, 100% { transform: translateY(0); }
            50% { transform: translateY(-15px); }
        }
        .animate-float {
            animation: gentleFloat 5s ease-in-out infinite;
        }

        /* FIXED DATE PICKER CSS */
        input[type="date"] {
            position: relative; /* Keeps the absolute child contained */
        }
        input[type="date"]::-webkit-calendar-picker-indicator {
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            opacity: 0;
            cursor: pointer;
        }

        .room-card-image-container {
            overflow: hidden;
        }
        .room-card-image-container img {
            transition: transform 0.5s ease;
        }
        .group:hover .room-card-image-container img {
            transform: scale(1.05);
        }

        /* CSS de nav/lang/google translate vive en componentes/header.php */
    </style>
</head>
<body class="bg-slate-50 font-sans text-slate-900 min-h-screen flex flex-col antialiased overflow-x-hidden">

    <?php $hasHero = true; include __DIR__ . '/componentes/header.php'; ?>

    <?php
    require_once __DIR__ . '/dev_env.php';
    // En localhost storagedir/ no existe (vive fuera del repo, en el server) —
    // usamos una imagen local de do_not_upload/ para poder ver el hero.
    $heroImgUrl = hp_is_localhost() ? '/do_not_upload/hero.jpg' : '/hero-img?p=index';
    ?>
    <section id="home" class="relative h-screen min-h-[700px] flex items-center justify-center">
        <div class="absolute inset-0 z-0 overflow-hidden">
            <div class="absolute inset-0 bg-cover bg-center bg-no-repeat md:bg-fixed" style="background-image: url('<?php echo htmlspecialchars($heroImgUrl); ?>');"></div>
            <div class="absolute inset-0 hero-gradient"></div>
        </div>

        <div class="relative z-10 text-center px-6 max-w-4xl fade-in">
            <h1 class="text-4xl md:text-6xl lg:text-7xl text-white mb-6 leading-tight font-serif">
                Your home in the heart of <span class="italic text-teal-300">Mendoza.</span>
            </h1>
            <p class="text-lg md:text-2xl text-white/90 mb-12 font-light tracking-wide">
                Where mountain adventure meets urban charm.
            </p>
        </div>

        <div class="absolute bottom-0 inset-x-0 translate-y-1/2 max-w-5xl mx-auto px-4 md:px-6 z-20">
            <?php
                $hero_today    = date('Y-m-d');
                $hero_tomorrow = date('Y-m-d', strtotime('+1 day'));
            ?>
            <form id="hero_book_form" action="book.php" method="GET" class="bg-[#E5E7EB] rounded-2xl p-5 md:p-8 shadow-2xl grid grid-cols-1 md:grid-cols-[1.3fr_1.3fr_0.7fr_1fr] gap-4 md:gap-6 items-end border border-slate-200 overflow-hidden">
                <?php
                    $sf_variant       = 'hero';
                    $sf_check_in      = '';
                    $sf_check_out     = '';
                    $sf_guests        = 1;
                    $sf_check_in_id   = 'hero_check_in';
                    $sf_check_out_id  = 'hero_check_out';
                    $sf_guests_id     = 'hero_guests_count';
                    include __DIR__ . '/_search_fields.php';
                ?>
                <button type="submit" class="bg-[#1c5457] text-white h-[50px] rounded-lg font-bold text-lg hover:bg-[#144042] transition-all shadow-md">Book Now</button>
            </form>
        </div>
    </section>

    <div class="h-40 md:h-20"></div>

    <!-- LA CASA: cuenta la historia antes de llegar a los botones de reserva -->
    <section id="the-house" data-track-view="ver_la_casa" class="py-16 px-6 max-w-7xl mx-auto w-full">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-12 items-center">
            <div>
                <span class="text-teal font-bold tracking-widest uppercase text-sm mb-4 block">The house</span>
                <h2 class="text-3xl md:text-5xl font-serif leading-tight mb-6">A heritage house, two minutes from Plaza Independencia</h2>
                <p class="text-slate-600 leading-relaxed mb-4">
                    Hostel Plaza lives in a traditional house from the early 20th century, in Mendoza's Ciudad Nueva, rebuilt after the 1861 earthquake.
                    High ceilings, thick walls and an inner courtyard, the way aristocratic Mendoza homes were built.
                </p>
                <p class="text-slate-600 leading-relaxed mb-8">
                    We kept the original floor tiles and woodwork. Look for them in the common areas: small details left behind for the history buffs staying with us.
                </p>
                <a href="history" onclick="gtag('event','casa_click',{location:'home_the_house',transport_type:'beacon'})"
                   class="inline-flex items-center gap-2 py-4 px-8 bg-teal text-white rounded-2xl font-bold transition-all shadow-sm border-2 border-teal hover:bg-teal-hover">
                    Read the story of the house <i data-lucide="arrow-right" class="w-4 h-4"></i>
                </a>
            </div>
            <div class="grid grid-cols-2 gap-4">
                <?php
                $homeAmenities = [
                    ['coffee',   'Free breakfast included'],
                    ['wifi',     'Free fiber-optic Wi-Fi'],
                    ['utensils', 'Fully equipped shared kitchen'],
                    ['flame',    'Courtyard with parrilla (BBQ)'],
                    ['sofa',     'Shared lounge and TV room'],
                    ['luggage',  'Free luggage storage after check-out'],
                    ['languages','Staff speaks Spanish, English and Portuguese'],
                    ['calendar-heart', 'Communal dinners, wine tastings and tours'],
                ];
                foreach ($homeAmenities as [$icon, $label]): ?>
                <div class="flex items-start gap-3 bg-white rounded-2xl border border-slate-100 shadow-sm p-4">
                    <div class="w-9 h-9 rounded-xl bg-teal/10 flex items-center justify-center shrink-0">
                        <i data-lucide="<?php echo $icon; ?>" class="w-5 h-5 text-teal"></i>
                    </div>
                    <p class="text-sm font-medium text-slate-700 leading-snug pt-1.5"><?php echo htmlspecialchars($label); ?></p>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <section id="rooms"class="py-16 px-6 max-w-7xl mx-auto w-full bg-slate-50">
        <?php hp_carrousel([
            'id'      => 'rooms',
            'eyebrow' => 'Rest & Recharge',
            'title'   => 'Private & Shared Rooms',
            'items'   => $rooms,
            'card'    => function ($room) { ?>
            <div class="<?php echo HP_CARROUSEL_SLIDE; ?> group bg-white rounded-[2rem] overflow-hidden shadow-sm hover:shadow-2xl transition-all duration-500 border border-slate-100 flex flex-col relative">
                <div class="h-72 relative room-card-image-container">
                    <img src="<?php echo htmlspecialchars($room['image']); ?>" alt="<?php echo htmlspecialchars($room['name']); ?>" class="w-full h-full object-cover" loading="lazy" decoding="async">

                    <div class="absolute inset-0 bg-gradient-to-t from-slate-900/60 via-transparent to-transparent opacity-60 group-hover:opacity-80 transition-opacity"></div>

                    <div class="absolute top-5 right-5 bg-white/95 backdrop-blur-sm px-4 py-1.5 rounded-full text-[10px] font-bold uppercase tracking-widest text-slate-900 shadow-sm border border-white/20">
                        <?php echo htmlspecialchars($room['type']); ?>
                    </div>

                </div>

                <div class="p-8 flex-1 flex flex-col bg-white z-10">
                    <div class="flex justify-between items-start mb-3">
                        <h3 class="text-2xl font-serif font-bold text-slate-900 leading-tight pr-4"><?php echo htmlspecialchars($room['name']); ?></h3>
                        <div class="flex items-center gap-1.5 text-slate-500 bg-slate-50 px-3 py-1.5 rounded-lg border border-slate-100 flex-shrink-0">
                            <i data-lucide="users" class="w-4 h-4 text-teal"></i>
                            <span class="text-sm font-bold text-slate-700"><?php echo htmlspecialchars($room['capacity']); ?></span>
                        </div>
                    </div>

                    <p class="text-slate-500 text-sm leading-relaxed mb-8 line-clamp-3">
                        <?php echo htmlspecialchars($room['description']); ?>
                    </p>

                    <div class="mt-auto flex gap-2">
                        <a href="room.php?id=<?php echo urlencode($room['id']); ?>" class="flex-1 block text-center py-4 bg-white text-teal rounded-2xl font-bold transition-all shadow-sm border-2 border-teal hover:bg-teal-light group-hover:shadow-md">
                            View
                        </a>
                        <a href="book.php?room_id=<?php echo urlencode($room['id']); ?>" onclick="gtag('event','click_reservar',{location:'home_rooms',transport_type:'beacon'})" class="flex-1 block text-center py-4 bg-teal text-white rounded-2xl font-bold transition-all shadow-sm border-2 border-teal hover:bg-teal-hover group-hover:shadow-md">
                            Book Now
                        </a>
                    </div>
                </div>
            </div>
            <?php },
        ]); ?>
        <div class="text-center mt-10">
            <a href="rooms" onclick="gtag('event','ver_habitaciones',{location:'home_rooms_all',transport_type:'beacon'})"
               class="inline-flex items-center gap-2 py-4 px-8 bg-white text-teal rounded-2xl font-bold transition-all shadow-sm border-2 border-teal hover:bg-slate-50">
                View all rooms &amp; prices <i data-lucide="arrow-right" class="w-4 h-4"></i>
            </a>
        </div>
    </section>

    <!-- POR QUÉ RESERVAR DIRECTO + bot y persona -->
    <section id="book-direct" data-track-view="ver_beneficios_directo" class="py-16 px-6 bg-teal text-white">
        <div class="max-w-7xl mx-auto">
            <div class="max-w-3xl mb-12">
                <span class="text-teal-200 font-bold tracking-widest uppercase text-sm mb-4 block">Book direct</span>
                <h2 class="text-3xl md:text-5xl font-serif leading-tight mb-4">Why book directly with us</h2>
                <p class="text-white/80 text-lg">Same house, same rooms, and you deal with the people who will welcome you.</p>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
                <?php
                $directReasons = [
                    ['wallet',          'Pay at check-in',        'No payment required upfront. You can also pay a deposit online if you prefer.'],
                    ['calendar-check',  'Flexible cancellation',  'Choose the flexible rate and cancel free of charge up to 48 hours before check-in.'],
                    ['message-circle',  'A real person, in your language', 'Our team speaks Spanish, English and Portuguese and answers by WhatsApp.'],
                    ['map',             'Local tips and tours',   'We arrange wine tours, paragliding and rafting, and tell you what to do in Mendoza.'],
                ];
                foreach ($directReasons as [$icon, $ttl, $txt]): ?>
                <div class="bg-white/10 border border-white/15 rounded-3xl p-6">
                    <i data-lucide="<?php echo $icon; ?>" class="w-7 h-7 text-teal-200 mb-4"></i>
                    <h3 class="font-bold text-lg mb-2"><?php echo htmlspecialchars($ttl); ?></h3>
                    <p class="text-white/80 text-sm leading-relaxed"><?php echo htmlspecialchars($txt); ?></p>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="mt-12 grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div class="bg-white text-slate-900 rounded-3xl p-8">
                    <h3 class="font-serif font-bold text-2xl mb-2">Ready to book?</h3>
                    <p class="text-slate-500 mb-6">Check live availability and prices for your dates.</p>
                    <a href="book" onclick="gtag('event','click_reservar',{location:'home_book_direct',transport_type:'beacon'})"
                       class="inline-block py-4 px-8 bg-teal text-white rounded-2xl font-bold transition-all shadow-sm hover:bg-teal-hover">Check availability</a>
                </div>
                <div class="bg-white text-slate-900 rounded-3xl p-8">
                    <h3 class="font-serif font-bold text-2xl mb-2">Two ways to get an answer</h3>
                    <p class="text-slate-500 mb-4 leading-relaxed">
                        Our WhatsApp assistant replies right away about prices, rooms, parking and location.
                        For reservations and special requests, a person from our team takes over.
                    </p>
                    <a href="https://api.whatsapp.com/send/?phone=5492612592729" onclick="gtag('event','whatsapp_click',{location:'home_book_direct'})"
                       class="inline-flex items-center gap-2 py-3 px-6 border-2 border-teal text-teal rounded-2xl font-bold transition-all hover:bg-slate-50">
                        <i data-lucide="message-circle" class="w-4 h-4"></i> Chat on WhatsApp
                    </a>
                </div>
            </div>
        </div>
    </section>

    <?php if ($areas): ?>
    <section id="areas" class="bg-white border-y border-slate-100">
        <div class="py-16 px-6 max-w-7xl mx-auto w-full">
            <?php hp_carrousel([
                'id'      => 'areas',
                'eyebrow' => 'Common Areas',
                'title'   => 'Take a look inside our house',
                'items'   => $areas,
                'card'    => function ($area) { ?>
                <div class="<?php echo HP_CARROUSEL_SLIDE; ?> group bg-white rounded-[2rem] overflow-hidden shadow-sm hover:shadow-2xl transition-all duration-500 border border-slate-100 flex flex-col relative">
                    <div class="h-72 relative room-card-image-container bg-slate-200">
                        <?php if ($area['image'] !== ''): ?>
                        <img src="<?php echo htmlspecialchars(hp_area_photo_src($area['image'], 1000)); ?>" alt="<?php echo htmlspecialchars($area['title']); ?>" class="w-full h-full object-cover" loading="lazy">
                        <?php endif; ?>
                        <div class="absolute inset-0 bg-gradient-to-t from-slate-900/60 via-transparent to-transparent opacity-60 group-hover:opacity-80 transition-opacity"></div>
                    </div>

                    <div class="p-8 flex-1 flex flex-col bg-white z-10">
                        <h3 class="text-2xl font-serif font-bold text-slate-900 leading-tight mb-3"><?php echo htmlspecialchars($area['title']); ?></h3>
                        <p class="text-slate-500 text-sm leading-relaxed mb-8 line-clamp-3"><?php echo htmlspecialchars($area['text']); ?></p>
                        <div class="mt-auto">
                            <a href="area/<?php echo htmlspecialchars(rawurlencode($area['slug'])); ?>" onclick="gtag('event','area_click',{location:'home_carousel',area:<?php echo htmlspecialchars(json_encode($area['slug']), ENT_QUOTES); ?>})" class="block text-center py-4 bg-teal text-white rounded-2xl font-bold transition-all shadow-sm border-2 border-teal hover:bg-teal-hover group-hover:shadow-md">
                                View
                            </a>
                        </div>
                    </div>
                </div>
                <?php },
            ]); ?>
        </div>
    </section>
    <?php endif; ?>

    <section id="plaza-events" class="py-16 px-6 max-w-7xl mx-auto w-full relative">
        <?php hp_carrousel([
            'id'       => 'events',
            'eyebrow'  => "What's Happening",
            'title'    => 'Hostel Plaza Events',
            'subtitle' => 'Join us for unforgettable nights and local culture right here at the hostel.',
            'items'    => $plazaEvents,
            'card'     => function ($pevent) {
                // Fix: Translate Admin Panel keys to frontend keys
                $title = $pevent['name'] ?? $pevent['title'] ?? 'Special Event';
                $subtitle = $pevent['description'] ?? $pevent['subtitle'] ?? '';

                // Fix: Split the Admin "Date" string (e.g. "20 AGO") into the two badge lines
                $day = $pevent['day'] ?? '';
                $month = $pevent['month'] ?? '';
                if (!empty($pevent['date'])) {
                    $dateParts = explode(' ', trim($pevent['date']));
                    $day = $dateParts[0] ?? '';
                    $month = $dateParts[1] ?? '';
                }
            ?>
                <div class="event-card snap-start shrink-0 bg-white rounded-[2rem] shadow-xl border border-slate-100 overflow-hidden group relative flex flex-col h-[400px]">

                    <div class="relative h-[300px] w-full overflow-hidden">
                        <img src="<?php echo htmlspecialchars($pevent['image'] ?? ''); ?>" alt="Event" loading="lazy" class="w-full h-full object-cover transition-transform duration-700 group-hover:scale-105" onerror="this.onerror=null;this.src='data:image/svg+xml;utf8,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 400 300%22><rect fill=%22%23e9ecef%22 width=%22400%22 height=%22300%22/><text x=%22200%22 y=%22160%22 text-anchor=%22middle%22 font-family=%22sans-serif%22 font-size=%2218%22 fill=%22%23888%22>Hostel Plaza</text></svg>'">

                        <div class="absolute top-4 left-4 bg-white/95 backdrop-blur-sm text-slate-900 flex flex-col items-center justify-center w-14 h-16 rounded-xl shadow-lg border border-slate-100/50 z-10">
                            <span class="font-serif font-bold text-2xl leading-none mt-1 text-teal"><?php echo htmlspecialchars($day); ?></span>
                            <span class="text-[10px] font-bold uppercase tracking-widest mt-0.5 text-slate-500"><?php echo htmlspecialchars($month); ?></span>
                        </div>
                    </div>

                    <div class="flex-1 bg-white flex flex-col items-center justify-center p-6 text-center border-t border-slate-100 relative z-20">
                        <h3 class="font-serif font-bold text-xl text-slate-900 leading-tight mb-1 truncate w-full"><?php echo htmlspecialchars($title); ?></h3>
                        <p class="text-[11px] text-teal uppercase tracking-widest font-bold truncate w-full"><?php echo htmlspecialchars($subtitle); ?></p>
                    </div>
                </div>
            <?php },
        ]); ?>
    </section>

    <section id="location" class="py-16 px-6 bg-slate-50">
        <div class="max-w-7xl mx-auto">
            <div class="text-left mb-12">
                <span class="text-teal font-bold tracking-widest uppercase text-sm mb-4 block">How to find us</span>
                <h2 class="text-4xl md:text-5xl font-serif">Our Location</h2>
            </div>
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8 items-stretch">

                <div class="flex flex-col justify-center gap-8">
                    <div class="flex items-start gap-4">
                        <div class="w-10 h-10 rounded-xl bg-teal/10 flex items-center justify-center shrink-0 mt-0.5">
                            <i data-lucide="map-pin" class="w-5 h-5 text-teal"></i>
                        </div>
                        <div>
                            <p class="font-bold text-slate-900 mb-1">Address</p>
                            <p class="text-slate-500 leading-relaxed">Av. Bartolomé Mitre 1237<br>Capital, Mendoza, Argentina</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-4">
                        <div class="w-10 h-10 rounded-xl bg-teal/10 flex items-center justify-center shrink-0 mt-0.5">
                            <i data-lucide="phone" class="w-5 h-5 text-teal"></i>
                        </div>
                        <div>
                            <p class="font-bold text-slate-900 mb-1">WhatsApp</p>
                            <a href="https://api.whatsapp.com/send/?phone=5492612592729" onclick="gtag('event','whatsapp_click',{location:'home_contact'})" class="text-slate-500 hover:text-teal transition-colors">+54 9 2612 59-2729</a>
                        </div>
                    </div>
                    <div class="flex items-start gap-4">
                        <div class="w-10 h-10 rounded-xl bg-teal/10 flex items-center justify-center shrink-0 mt-0.5">
                            <i data-lucide="mail" class="w-5 h-5 text-teal"></i>
                        </div>
                        <div>
                            <p class="font-bold text-slate-900 mb-1">Email</p>
                            <a href="mailto:reservas@hostelplaza.com.ar" class="text-slate-500 hover:text-teal transition-colors">reservas@hostelplaza.com.ar</a>
                        </div>
                    </div>
                    <a href="https://www.google.com/maps/dir/?api=1&destination=-32.8882652,-68.8438826"
                       target="_blank"
                       class="inline-flex items-center justify-center gap-2 py-4 px-6 bg-teal text-white rounded-2xl font-bold transition-all shadow-sm border-2 border-teal hover:bg-teal-hover w-fit">
                        <i data-lucide="navigation" class="w-4 h-4"></i> Get Directions
                    </a>
                </div>

                <div class="lg:col-span-2 rounded-3xl overflow-hidden shadow-xl border border-slate-200 min-h-[380px]">
                    <iframe
                        src="https://maps.google.com/maps?q=-32.8882652,-68.8438826&z=16&output=embed"
                        width="100%"
                        height="100%"
                        style="min-height:380px; border:0; display:block;"
                        allowfullscreen=""
                        loading="lazy"
                        referrerpolicy="no-referrer-when-downgrade"
                        title="Hostel Plaza location">
                    </iframe>
                </div>

            </div>
        </div>
    </section>

    <section class="relative bg-booking py-24 overflow-hidden">
        <div class="absolute inset-0 z-0 opacity-20">
            <img src="https://cf.bstatic.com/xdata/images/hotel/max1024x768/1337158401.jpg?k=b28097b21b7c0273&o=" alt="Hostel Plaza" class="w-full h-full object-cover" loading="lazy" decoding="async">
        </div>
        <div class="max-w-7xl mx-auto px-6 relative z-10">
            <div class="flex flex-col md:flex-row justify-between items-end mb-16 gap-6">
                <div>
                    <span class="text-blue-200 font-bold tracking-widest uppercase text-sm mb-4 flex items-center gap-2">
                        <div class="w-6 h-6 bg-white text-booking rounded flex items-center justify-center font-black text-xs">B.</div> Verified Guest Reviews
                    </span>
                    <h2 class="text-4xl md:text-5xl leading-tight font-serif text-white">See what our guests say.</h2>
                </div>
                <div class="flex items-center gap-4 bg-white px-6 py-4 rounded-2xl shadow-xl">
                    <div class="bg-booking text-white font-bold text-2xl px-3 py-2 rounded-t-xl rounded-br-xl rounded-bl-sm">9.0</div>
                    <div><p class="font-bold text-slate-900 leading-none">Superb</p><p class="text-slate-500 text-xs mt-1 font-medium">Based on 276 reviews</p></div>
                </div>
            </div>

            <div id="reviews-grid" class="grid grid-cols-1 md:grid-cols-3 gap-8 [&>div:nth-child(n+2)]:hidden md:[&>div:nth-child(n+2)]:flex">

                <div class="bg-white rounded-3xl p-8 shadow-2xl flex flex-col h-full relative group hover:-translate-y-2 transition-transform">
                    <div class="flex items-center gap-4 mb-6">
                        <div class="w-12 h-12 bg-slate-100 rounded-full flex items-center justify-center text-slate-400 font-bold text-lg">M</div>
                        <div><p class="font-bold text-slate-900">Marco</p><p class="text-xs text-slate-500 uppercase tracking-wider">Italy</p></div>
                    </div>
                    <p class="text-slate-600 leading-relaxed italic flex-1">"The atmosphere was great, very easy to meet people. The staff is super helpful and organized amazing asado nights. Highly recommend for solo travelers!"</p>
                    <div class="mt-6 pt-6 border-t border-slate-50 flex gap-1">
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                        <i data-lucide="star" class="w-4 h-4 text-slate-300"></i>
                    </div>
                </div>

                <div class="bg-white rounded-3xl p-8 shadow-2xl flex flex-col h-full relative group hover:-translate-y-2 transition-transform">
                    <div class="flex items-center gap-4 mb-6">
                        <div class="w-12 h-12 bg-slate-100 rounded-full flex items-center justify-center text-slate-400 font-bold text-lg">S</div>
                        <div><p class="font-bold text-slate-900">Sarah</p><p class="text-xs text-slate-500 uppercase tracking-wider">USA</p></div>
                    </div>
                    <p class="text-slate-600 leading-relaxed italic flex-1">"Everything was clean and the location is perfect, right near the main plaza but on a quiet street. The beds are comfortable and the kitchen is well equipped."</p>
                    <div class="mt-6 pt-6 border-t border-slate-50 flex gap-1">
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                        <i data-lucide="star" class="w-4 h-4 text-slate-300"></i>
                    </div>
                </div>

                <div class="bg-white rounded-3xl p-8 shadow-2xl flex flex-col h-full relative group hover:-translate-y-2 transition-transform">
                    <div class="flex items-center gap-4 mb-6">
                        <div class="w-12 h-12 bg-slate-100 rounded-full flex items-center justify-center text-slate-400 font-bold text-lg">L</div>
                        <div><p class="font-bold text-slate-900">Lukas</p><p class="text-xs text-slate-500 uppercase tracking-wider">Germany</p></div>
                    </div>
                    <p class="text-slate-600 leading-relaxed italic flex-1">"Best hostel experience in Mendoza. The owners are local experts and helped us book everything from paragliding to wine tours at the best prices."</p>
                    <div class="mt-6 pt-6 border-t border-slate-50 flex gap-1">
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                        <i data-lucide="star" class="w-4 h-4 fill-booking text-booking"></i>
                    </div>
                </div>
            </div>

            <div class="mt-16 text-center">
                <a href="https://www.booking.com/hotel/ar/hostel-plaza-capital.html#tab-reviews" target="_blank" class="inline-flex items-center gap-3 bg-white text-booking px-10 py-4 rounded-xl font-bold text-lg hover:bg-slate-100 transition-all shadow-xl hover:-translate-y-1">
                    Read all 276 reviews on Booking.com <i data-lucide="external-link" class="w-5 h-5"></i>
                </a>
            </div>
        </div>
    </section>

    <?php include __DIR__ . '/componentes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <?php include __DIR__ . "/_flatpickr_i18n.php"; ?>
    <script>
        lucide.createIcons();

        // --- HERO BOOK FORM: flatpickr date pickers ---
        (function () {
            const addDays = (s, n) => {
                const d = new Date(s + 'T00:00:00');
                d.setDate(d.getDate() + n);
                return d.toISOString().split('T')[0];
            };

            let fpIn, fpOut;

            fpIn = flatpickr('#hero_check_in', {
                dateFormat: 'Y-m-d',
                minDate: 'today',
                disableMobile: true,
                onChange: function(selectedDates, dateStr) {
                    if (!dateStr) return;
                    const minOut = addDays(dateStr, 1);
                    fpOut.set('minDate', minOut);
                    if (!fpOut.selectedDates.length || fpOut.selectedDates[0] <= selectedDates[0]) {
                        fpOut.setDate(minOut, false);
                    }
                }
            });

            fpOut = flatpickr('#hero_check_out', {
                dateFormat: 'Y-m-d',
                minDate: addDays(new Date().toISOString().split('T')[0], 1),
                disableMobile: true,
            });

            document.getElementById('hero_book_form').addEventListener('submit', function(e) {
                const ci = document.getElementById('hero_check_in');
                const co = document.getElementById('hero_check_out');
                if (!ci.value || !co.value) { e.preventDefault(); return; }
                if (co.value <= ci.value) {
                    e.preventDefault();
                    alert('Check-out must be after check-in.');
                    return;
                }
                gtag('event', 'click_reservar', {location: 'home_hero', transport_type: 'beacon'});
            });
        })();

        // --- Medición: una vez por visita, cuando el bloque se ve en pantalla ---
        // (data-track-view="nombre_del_evento" en la <section>)
        (function () {
            const targets = document.querySelectorAll('[data-track-view]');
            if (!targets.length || !('IntersectionObserver' in window)) return;
            const io = new IntersectionObserver(function (entries) {
                entries.forEach(function (en) {
                    if (!en.isIntersecting) return;
                    gtag('event', en.target.getAttribute('data-track-view'), {location: 'home'});
                    io.unobserve(en.target);
                });
            }, {threshold: 0.4});
            targets.forEach(function (t) { io.observe(t); });
        })();

        // Review Randomizer Script
        document.addEventListener("DOMContentLoaded", function() {
            const grid = document.getElementById("reviews-grid");
            if (grid) {
                for (let i = grid.children.length; i >= 0; i--) {
                    grid.appendChild(grid.children[Math.random() * i | 0]);
                }
            }
        });

        function cleanURL(e, id) {
            if (window.location.pathname === '/' || window.location.pathname === '/index') {
                e.preventDefault();
                const element = document.getElementById(id);
                if (element) {
                    window.scrollTo({ top: element.offsetTop - 80, behavior: 'smooth' });
                    history.pushState("", document.title, window.location.pathname + window.location.search);
                }
            }
        }

        // Nav (google-translate, scroll, lang toggle, mobile menu) vive en componentes/header.php
    </script>

</body>
</html>
