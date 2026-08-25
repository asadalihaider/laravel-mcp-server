<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Seeder;

/**
 * Builds a marine engine spare-parts catalog: ten categories and sixty parts with
 * plausible SKUs, brands, margins and stock positions (including a few deliberately
 * at or below their reorder threshold so `low_stock_alert` has something to report).
 */
class CatalogSeeder extends Seeder
{
    /**
     * @var array<string, array{name: string, description: string}>
     */
    private const CATEGORIES = [
        'impellers-water-pumps' => [
            'name' => 'Impellers & Water Pumps',
            'description' => 'Raw-water impellers, pump housings and service kits for inboard and sterndrive engines.',
        ],
        'filters' => [
            'name' => 'Filters',
            'description' => 'Fuel, oil and air filtration, including water-separating fuel filter assemblies.',
        ],
        'anodes' => [
            'name' => 'Anodes',
            'description' => 'Sacrificial zinc, aluminium and magnesium anodes for shafts, hulls and heat exchangers.',
        ],
        'gaskets-seals' => [
            'name' => 'Gaskets & Seals',
            'description' => 'Head gaskets, exhaust gaskets, shaft seals and O-ring kits.',
        ],
        'fuel-systems' => [
            'name' => 'Fuel Systems',
            'description' => 'Lift pumps, injectors, fuel lines and primer bulbs.',
        ],
        'cooling-systems' => [
            'name' => 'Cooling Systems',
            'description' => 'Heat exchangers, thermostats, hoses and coolant.',
        ],
        'electrical-ignition' => [
            'name' => 'Electrical & Ignition',
            'description' => 'Alternators, starters, ignition coils, sensors and marine-grade wiring.',
        ],
        'drive-transmission' => [
            'name' => 'Drive & Transmission',
            'description' => 'Gearbox components, couplings, bellows and universal joints.',
        ],
        'propellers' => [
            'name' => 'Propellers',
            'description' => 'Aluminium and stainless propellers, hubs and prop nuts.',
        ],
        'lubricants-chemicals' => [
            'name' => 'Lubricants & Chemicals',
            'description' => 'Engine oils, gear lube, antifreeze and fuel treatments.',
        ],
    ];

    /**
     * category slug => list of [name, brand, description, cost cents, price cents,
     *                            stock on hand, reorder threshold, weight grams]
     *
     * @var array<string, list<array{0:string,1:string,2:string,3:int,4:int,5:int,6:int,7:int}>>
     */
    private const PRODUCTS = [
        'impellers-water-pumps' => [
            ['Raw Water Impeller 9-45500', 'Johnson', 'Neoprene impeller for Johnson F5B-9 pumps, six-blade with brass insert.', 1420, 3195, 42, 10, 180],
            ['Impeller Service Kit MD2020', 'Volvo Penta', 'Complete service kit: impeller, gasket, O-ring and cover screws for MD2020.', 3180, 6950, 18, 6, 340],
            ['Sea Water Pump Assembly 3593573', 'Volvo Penta', 'Complete raw-water pump assembly for D1/D2 series, bronze body.', 21400, 42900, 2, 3, 2600],
            ['Impeller 6HA-1 Yanmar', 'Yanmar', 'Six-blade nitrile impeller for Yanmar 6LP raw-water pumps.', 2260, 4890, 27, 8, 210],
            ['Pump Cover Plate & Gasket Set', 'Sierra', 'Stainless cover plate with paper gasket for Sherwood G-series pumps.', 940, 2250, 33, 8, 160],
            ['Impeller Puller Tool', 'Vetus', 'Two-jaw impeller extractor for pumps up to 90 mm bore.', 2650, 5990, 3, 4, 620],
        ],
        'filters' => [
            ['Fuel Filter Element 3838852', 'Volvo Penta', 'Primary fuel filter element, 10 micron, for D1 and D2 series.', 890, 2190, 64, 15, 130],
            ['Water Separating Fuel Filter 18-7983', 'Sierra', 'Spin-on 10-micron water separating fuel filter, 21 micron bypass.', 1180, 2790, 55, 15, 320],
            ['Oil Filter 119305-35151', 'Yanmar', 'Spin-on lube oil filter for Yanmar 3JH and 4JH series.', 760, 1890, 71, 20, 280],
            ['Air Filter Element 861495', 'Volvo Penta', 'Pleated paper air filter for AQ series petrol engines.', 1640, 3690, 22, 8, 210],
            ['Fuel Filter Assembly 500FG', 'Racor', 'Turbine series fuel filter/water separator, 227 litres per hour.', 18900, 36500, 3, 3, 3100],
            ['Racor Replacement Element 2010SM-OR', 'Racor', 'Aquabloc replacement element, 2 micron, for 500 series housings.', 3480, 7250, 25, 8, 420],
        ],
        'anodes' => [
            ['Shaft Anode 30mm Zinc', 'MG Duff', 'Two-piece zinc shaft anode for 30 mm propeller shafts.', 1560, 3450, 38, 10, 780],
            ['Sterndrive Anode Kit DPS', 'Volvo Penta', 'Complete magnesium anode kit for DPS-A sterndrives, fresh water use.', 6120, 12900, 11, 5, 1400],
            ['Heat Exchanger Pencil Anode 1/4 NPT', 'Sierra', 'Zinc pencil anode with brass plug, 1/4 inch NPT thread.', 420, 1090, 96, 25, 60],
            ['Hull Anode Teardrop 2.5kg', 'MG Duff', 'Bolt-on aluminium teardrop hull anode for brackish water.', 4290, 8950, 14, 6, 2500],
            ['Trim Tab Anode Alpha One', 'Mercruiser', 'Aluminium trim tab anode for Alpha One Gen II drives.', 1890, 4150, 19, 8, 640],
            ['Engine Anode Set MD2030', 'Volvo Penta', 'Set of three zinc pencil anodes with copper washers for MD2030.', 1720, 3990, 23, 8, 190],
        ],
        'gaskets-seals' => [
            ['Exhaust Elbow Gasket 861906', 'Volvo Penta', 'Graphite exhaust elbow gasket for AQ and KAD series.', 620, 1650, 47, 12, 70],
            ['Head Gasket Set 3JH', 'Yanmar', 'Complete cylinder head gasket set for Yanmar 3JH series.', 12400, 24900, 2, 3, 900],
            ['Prop Shaft Seal 35mm', 'Vetus', 'Lip seal for 35 mm stern gland, nitrile with stainless spring.', 1180, 2690, 26, 8, 90],
            ['O-Ring Kit Metric Assorted', 'Sierra', 'Assorted nitrile O-ring kit, 419 pieces in eighteen metric sizes.', 1980, 4590, 17, 6, 480],
            ['Gear Housing Seal Kit Alpha One', 'Mercruiser', 'Lower unit seal kit including shaft seals and O-rings.', 4650, 9450, 12, 5, 320],
            ['Heat Exchanger End Cap Gasket', 'Volvo Penta', 'Pair of rubber end cap gaskets for D2-55 heat exchangers.', 540, 1390, 41, 12, 50],
        ],
        'fuel-systems' => [
            ['Mechanical Lift Pump 129301-52020', 'Yanmar', 'Diaphragm fuel lift pump with manual priming lever for 4JH series.', 8900, 17900, 3, 4, 720],
            ['Electric Fuel Pump 12V Low Pressure', 'Facet', 'Solid state 12 V fuel pump, 0.2 bar, ISO 8846 ignition protected.', 6400, 13200, 15, 5, 540],
            ['Injector Nozzle 3JH 719122-53100', 'Yanmar', 'Reconditioned injector nozzle assembly, tested and calibrated.', 9800, 21500, 4, 4, 260],
            ['Fuel Primer Bulb 10mm', 'Sierra', 'EPA compliant primer bulb with 10 mm barbed fittings.', 890, 2290, 44, 12, 190],
            ['Fuel Hose A1-15 8mm (per metre)', 'Vetus', 'ISO 7840 A1-15 fire resistant fuel hose, 8 mm bore, sold per metre.', 640, 1590, 120, 30, 220],
            ['Fuel Tank Sender 300mm', 'Vetus', 'Marine fuel level sender, 240-33 ohm, 300 mm arm.', 4200, 8900, 13, 5, 410],
        ],
        'cooling-systems' => [
            ['Thermostat 75C 3582374', 'Volvo Penta', 'Wax element thermostat, 75 degrees Celsius, with sealing ring.', 2140, 4790, 29, 10, 140],
            ['Heat Exchanger D2-55', 'Volvo Penta', 'Copper-nickel heat exchanger core assembly for D2-55 engines.', 42800, 79500, 1, 2, 5400],
            ['Coolant Hose 38mm (per metre)', 'Vetus', 'Wire reinforced coolant hose, 38 mm bore, sold per metre.', 1290, 2990, 56, 15, 640],
            ['Header Tank Pressure Cap 0.9 bar', 'Yanmar', 'Pressure cap for expansion tanks, 0.9 bar release.', 1140, 2650, 21, 8, 110],
            ['Antifreeze Concentrate 5L', 'Volvo Penta', 'Ethylene glycol concentrate, nitrite free, five litre container.', 2890, 5990, 34, 10, 5300],
            ['Siphon Break Valve 19mm', 'Vetus', 'Anti-siphon valve for raw-water cooled exhaust systems.', 2380, 5290, 16, 6, 180],
        ],
        'electrical-ignition' => [
            ['Alternator 14V 115A 3831034', 'Volvo Penta', 'Marine alternator with integrated regulator, 14 V 115 A.', 34500, 64900, 1, 2, 6100],
            ['Starter Motor 12V 2.2kW', 'Yanmar', 'Marine starter motor for 3JH and 4JH series, 12 V 2.2 kW.', 28600, 54900, 5, 3, 4800],
            ['Ignition Coil 3854002', 'Mercruiser', 'Ignition coil for Thunderbolt IV and V distributor systems.', 5400, 11900, 12, 5, 690],
            ['Engine Wiring Harness Extension 5m', 'Sierra', 'Eight-pin engine harness extension, five metres, tinned copper.', 7200, 14900, 9, 4, 1300],
            ['Oil Pressure Sender 5 bar', 'VDO', 'Single pole oil pressure sender, 10-184 ohm, 5 bar range.', 3100, 6890, 18, 6, 170],
            ['Battery Isolator Switch 300A', 'Blue Sea', 'Heavy duty battery switch, 300 A continuous, ignition protected.', 5900, 11500, 22, 8, 780],
            ['Glow Plug 12V 3TNV', 'Yanmar', 'Sheathed glow plug for 3TNV and 4TNV series engines.', 1980, 4390, 31, 10, 90],
        ],
        'drive-transmission' => [
            ['Flexible Coupling 35mm', 'Vetus', 'Bell housing flexible shaft coupling for 35 mm shafts.', 14200, 28900, 6, 3, 3200],
            ['Bellows Kit Alpha One Gen II', 'Mercruiser', 'Complete transom bellows kit: exhaust, U-joint and shift bellows.', 9600, 19500, 10, 4, 1900],
            ['Universal Joint Assembly', 'Sierra', 'U-joint assembly for Alpha One drives with heavy duty crosses.', 12800, 24900, 5, 3, 2400],
            ['Gimbal Bearing 30-60794A4', 'Mercruiser', 'Sealed gimbal bearing for Alpha and Bravo transom assemblies.', 4800, 9900, 14, 5, 520],
            ['Gearbox Oil Cooler ZF25', 'ZF', 'Tube-in-shell gearbox oil cooler for ZF25 and ZF25A transmissions.', 19800, 37900, 2, 2, 2800],
            ['Shift Cable 33C 3.6m', 'Sierra', 'Type 33C control cable, 3.6 metre, universal shift and throttle.', 3400, 7290, 24, 8, 1100],
        ],
        'propellers' => [
            ['Propeller 3-Blade 14x11 Aluminium', 'Solas', 'Three-blade aluminium propeller, 14 x 11, right hand rotation.', 11400, 22900, 8, 4, 3400],
            ['Propeller 4-Blade 15.5x17 Stainless', 'Solas', 'Four-blade stainless propeller, 15.5 x 17, high thrust profile.', 38900, 72500, 0, 2, 5900],
            ['Prop Nut Kit Alpha One', 'Mercruiser', 'Propeller nut, thrust washer, tab washer and spline kit.', 1780, 4190, 21, 8, 380],
            ['Flo-Torq II Hub Kit', 'Mercruiser', 'Replacement rubber drive hub kit for Flo-Torq II propellers.', 4200, 8790, 11, 5, 640],
            ['Rope Cutter 35mm Shaft', 'Ambassador', 'Stainless rope cutter for 35 mm shafts, disc and blade set.', 24500, 46900, 2, 2, 1700],
            ['Folding Propeller 2-Blade 15x10', 'Gori', 'Two-blade folding propeller for saildrive, 15 x 10 inch.', 68000, 124500, 2, 1, 4200],
        ],
        'lubricants-chemicals' => [
            ['Engine Oil 15W-40 5L', 'Volvo Penta', 'Mineral marine engine oil, API CI-4, five litre container.', 3200, 6490, 48, 12, 4600],
            ['Gear Lube 80W-90 1L', 'Mercruiser', 'High performance gear lubricant for sterndrive lower units.', 1490, 3390, 52, 15, 980],
            ['Diesel Fuel Treatment 500ml', 'Startron', 'Enzyme fuel treatment, prevents diesel bug and stabilises fuel.', 1680, 3790, 37, 12, 560],
            ['Marine Grease PTFE 500g', 'Quicksilver', 'Water resistant PTFE grease for splines, cables and bearings.', 1120, 2590, 29, 10, 540],
            ['Contact Cleaner Spray 400ml', 'CRC', 'Fast evaporating electrical contact cleaner, plastic safe.', 780, 1990, 43, 12, 420],
            ['Antifoul Primer 750ml', 'International', 'Etch primer for aluminium sterndrives and outdrives.', 2450, 5290, 16, 6, 900],
        ],
    ];

    public function run(): void
    {
        foreach (self::CATEGORIES as $slug => $attributes) {
            $category = Category::query()->create([
                'slug' => $slug,
                'name' => $attributes['name'],
                'description' => $attributes['description'],
            ]);

            foreach (self::PRODUCTS[$slug] as $index => $row) {
                [$name, $brand, $description, $cost, $price, $stock, $threshold, $weight] = $row;

                Product::query()->create([
                    'category_id' => $category->id,
                    'sku' => $this->sku($slug, $index),
                    'name' => $name,
                    'brand' => $brand,
                    'description' => $description,
                    'cost_cents' => $cost,
                    'price_cents' => $price,
                    'currency' => 'EUR',
                    'stock_on_hand' => $stock,
                    'reorder_threshold' => $threshold,
                    'weight_grams' => $weight,
                    'is_active' => true,
                ]);
            }
        }
    }

    private function sku(string $slug, int $index): string
    {
        $prefix = strtoupper(substr(preg_replace('/[^a-z]/', '', $slug) ?? 'PART', 0, 3));

        return sprintf('%s-%04d', $prefix, 1001 + $index);
    }
}
