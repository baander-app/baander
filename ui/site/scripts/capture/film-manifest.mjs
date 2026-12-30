// The films and series the website pictures are captured from. Every title, plot and poster but one
// is invented for this file. The one is Big Buck Bunny, (c) 2008 Blender Foundation,
// www.bigbuckbunny.org, licensed under CC BY 3.0; its file is given to sample-films.mjs.
import { curve, disc, path, polygon, range, rect, ring, stroke, turned } from './drawing.mjs';

/** The size a poster is drawn at. A drawing covers it whole, with its subject in the middle half, which a backdrop shows. */
export const POSTER = { width: 1000, height: 1500 };

const sky = color => rect(0, 0, POSTER.width, POSTER.height, color);

// One flat geometric design per title.
const posters = {
  // A striped tower whose lamp throws two beams over a dark sea.
  lighthouse: () => [
    sky('#13233f'),
    polygon([[560, 420], [-60, 180], [-60, 480]], '#f4d35e'),
    polygon([[560, 420], [1060, 300], [1060, 540]], '#d9b23f'),
    polygon([[478, 480], [642, 480], [700, 1020], [420, 1020]], '#f3ead7'),
    polygon([[467, 580], [653, 580], [666, 700], [454, 700]], '#d1495b'),
    polygon([[442, 820], [678, 820], [691, 940], [429, 940]], '#d1495b'),
    rect(495, 370, 130, 110, '#f7c948'),
    polygon([[475, 370], [645, 370], [560, 290]], '#d1495b'),
    rect(0, 1000, 1000, 500, '#1f5f74'),
    range(5).map(index => path(`M${index * 220 - 60},1050a55,34 0 0 1 110,0z`, '#2e8296')),
  ],
  // Nine small satellites on three orbits around a planet's edge.
  satellites: () => [
    sky('#1b1433'),
    [980, 800, 620].map(radius => ring(500, 1240, radius, '#4a3b78', 5)),
    disc(500, 1240, 430, '#ef7b45'),
    path('M70,1240a430,430 0 0 1 860,0a620,300 0 0 0 -860,0z', '#f6a15b'),
    [[980, -62], [800, -120], [800, -102], [800, -84], [800, -65], [620, -130], [620, -108], [620, -72], [620, -50]].map(([radius, angle], index) => {
      const x = 500 + radius * Math.cos(angle * Math.PI / 180);
      const y = 1240 + radius * Math.sin(angle * Math.PI / 180);
      return turned(angle + 90, `${rect(x - 52, y - 9, 104, 18, '#8fd3c8')}${disc(x, y, 24, index === 3 ? '#ef7b45' : '#f3ead7')}`, x, y);
    }),
  ],
  // An abacus whose rods are waves.
  arithmetic: () => [
    sky('#e9f1ea'),
    rect(0, 1040, 1000, 460, '#0f6f72'),
    range(5).map(row => curve(`M-40,${470 + row * 150}q130,-70 260,0t260,0t260,0t260,0t260,0`, row > 3 ? '#8fd3c8' : '#0f6f72', 14)),
    [[1, 2, 6], [2, 3, 4], [0, 5, 6], [1, 4, 5], [2, 3, 6]].map((beads, row) => beads.map((slot) => {
      const x = 80 + slot * 140;
      return disc(x, 470 + row * 150 + Math.sin((x + 40) / 260 * Math.PI) * -35, 58, ['#f2714f', '#f4b942', '#14404a'][(slot + row) % 3]);
    })),
  ],
  // A fox's face between two signal lamps.
  fox: () => [
    sky('#f5e9cf'),
    rect(0, 1120, 1000, 380, '#2d5a4a'),
    polygon([[210, 500], [330, 760], [470, 640]], '#c9502c'),
    polygon([[790, 500], [670, 760], [530, 640]], '#c9502c'),
    polygon([[200, 690], [800, 690], [500, 1160]], '#e8743b'),
    polygon([[200, 690], [420, 820], [500, 1160]], '#f7efe0'),
    polygon([[800, 690], [580, 820], [500, 1160]], '#f7efe0'),
    disc(500, 1140, 42, '#2b2320'),
    disc(395, 790, 26, '#2b2320'),
    disc(605, 790, 26, '#2b2320'),
    rect(92, 560, 16, 600, '#2b2320'),
    rect(892, 560, 16, 600, '#2b2320'),
    disc(100, 540, 62, '#d23f3f'),
    disc(900, 540, 62, '#3f9d5f'),
  ],
  // A map folded three times, with one red route.
  cartographer: () => [
    sky('#e3a72f'),
    [[140, 0, '#fbf3df'], [380, 70, '#e8d9b6'], [620, 0, '#fbf3df']].map(([x, drop, fill]) => polygon([[x, 470 + drop], [x + 240, 540 - drop], [x + 240, 1140 - drop], [x, 1070 + drop]], fill)),
    curve('M150,900c90,-60 150,-40 230,20', '#7fb7a4', 26),
    curve('M380,920c80,60 160,40 240,-30', '#7fb7a4', 26),
    curve('M620,890c80,-70 160,-20 230,10', '#7fb7a4', 26),
    curve('M210,650L380,740L500,660L620,760L745,650', '#c8452f', 14),
    disc(210, 650, 26, '#c8452f'),
    [45, -45].map(angle => turned(angle, rect(761, 570, 18, 100, '#c8452f'), 770, 620)),
    polygon([[250, 1010], [300, 920], [350, 1010]], '#35524a'),
    polygon([[690, 820], [730, 750], [770, 820]], '#35524a'),
  ],
  // The front of a lit tram in falling snow.
  tram: () => [
    sky('#22324f'),
    stroke(0, 420, 1000, 340, '#8fa3bd', 6),
    stroke(500, 380, 420, 520, '#8fa3bd', 8),
    `<rect x="250" y="520" width="500" height="620" rx="60" fill="#c8452f"/>`,
    `<rect x="300" y="590" width="400" height="250" rx="28" fill="#fbe3a1"/>`,
    rect(490, 590, 20, 250, '#c8452f'),
    rect(250, 900, 500, 36, '#f3ead7'),
    disc(340, 1020, 40, '#fbe3a1'),
    disc(660, 1020, 40, '#fbe3a1'),
    rect(0, 1140, 1000, 360, '#e8eef4'),
    range(46).map(index => disc((index * 379) % 1000, (index * 257) % 1130, 7 + (index % 3) * 4, '#e8eef4')),
  ],
  // A kite over sloping fields.
  kite: () => [
    sky('#f6efe2'),
    disc(240, 520, 110, '#f4b942'),
    polygon([[0, 980], [1000, 820], [1000, 1500], [0, 1500]], '#5b86c5'),
    polygon([[0, 1130], [1000, 960], [1000, 1500], [0, 1500]], '#3b62a6'),
    polygon([[0, 1300], [1000, 1130], [1000, 1500], [0, 1500]], '#264478'),
    curve('M640,800C600,900 700,930 640,1030S560,1130 420,1210', '#2b2320', 7),
    turned(18, `${polygon([[680, 400], [830, 580], [680, 820], [530, 580]], '#d23f3f')}${polygon([[680, 400], [830, 580], [680, 580]], '#ec6a54')}${polygon([[680, 820], [530, 580], [680, 580]], '#a62d33')}`, 680, 600),
  ],
  // Rows of round trees; one of them is a machine.
  orchard: () => [
    sky('#cfe0b4'),
    range(3).map(row => range(3).map((column) => {
      const x = 200 + column * 300;
      const y = 520 + row * 270;
      const machine = row === 1 && column === 1;
      return [
        rect(x - 14, y + 60, 28, 130, '#5b4636'),
        machine
          ? [range(8).map(tooth => turned(tooth * 45, rect(x - 26, y - 142, 52, 60, '#d1495b'), x, y)), disc(x, y, 112, '#d1495b'), disc(x, y, 46, '#cfe0b4')]
          : [disc(x, y, 112, (row + column) % 2 ? '#3f8f4f' : '#2f6f46'), disc(x - 40, y - 24, 15, '#f2714f'), disc(x + 36, y + 22, 15, '#f2714f'), disc(x + 24, y - 52, 15, '#f2714f')],
      ];
    })),
  ],
  // A lit ferry and its reflection under a low moon.
  ferry: () => [
    sky('#0f3b43'),
    disc(700, 520, 130, '#f3ead7'),
    rect(0, 900, 1000, 600, '#0a2a31'),
    polygon([[130, 780], [870, 780], [790, 900], [210, 900]], '#e8743b'),
    rect(270, 670, 460, 110, '#f3ead7'),
    rect(360, 580, 250, 90, '#f3ead7'),
    rect(520, 480, 60, 100, '#e8743b'),
    range(6).map(index => rect(300 + index * 70, 700, 40, 44, '#f4b942')),
    range(3).map(index => rect(390 + index * 70, 606, 40, 40, '#f4b942')),
    range(4).map(index => rect(210 + index * 44, 945 + index * 50, 580 - index * 88, 18, index % 2 ? '#e8743b' : '#f4b942')),
  ],
  // Umbrellas from above in the rain.
  umbrellas: () => [
    sky('#d9dee6'),
    range(30).map(index => stroke((index * 293) % 1000, (index * 409) % 1040, ((index * 293) % 1000) - 18, ((index * 409) % 1040) + 70, '#a9b6c8', 9)),
    [[330, 480, 210, '#e8597a', '#f28aa0'], [720, 690, 230, '#f4b942', '#f9d27e'], [290, 930, 200, '#2f7f8f', '#5aa9b5']].map(([x, y, radius, dark, light]) => [
      range(8).map((slice) => {
        const at = angle => [x + radius * Math.cos(angle * Math.PI / 4), y + radius * Math.sin(angle * Math.PI / 4)];
        return polygon([[x, y], at(slice), at(slice + 1)], slice % 2 ? dark : light);
      }),
      disc(x, y, 18, '#2b2320'),
    ]),
  ],
  // Layered peaks before a low sun.
  granite: () => [
    sky('#f3d9b8'),
    disc(620, 640, 190, '#e8743b'),
    polygon([[-120, 1100], [260, 560], [640, 1100]], '#8b8f9c'),
    polygon([[260, 560], [330, 660], [270, 700], [210, 650], [190, 660]], '#f7f4ec'),
    polygon([[360, 1120], [760, 700], [1140, 1120]], '#666c7e'),
    polygon([[760, 700], [830, 776], [770, 810], [700, 764]], '#f7f4ec'),
    polygon([[-80, 1500], [340, 900], [800, 1500]], '#3f4557'),
    polygon([[420, 1500], [820, 980], [1240, 1500]], '#2a2f3f'),
    rect(0, 1380, 1000, 120, '#2a2f3f'),
  ],
  // Twelve doors, one of them open.
  doors: () => [
    sky('#f0e4d2'),
    range(12).map((index) => {
      const x = 95 + (index % 4) * 210;
      const y = 430 + Math.floor(index / 4) * 260;
      const fill = ['#d1495b', '#2f7f8f', '#e3a72f', '#3f6b4f', '#7a5a9e', '#e8743b'][(index * 5 + Math.floor(index / 4)) % 6];
      return index === 6
        ? [rect(x, y, 180, 220, '#2b2320'), polygon([[x, y], [x + 70, y + 26], [x + 70, y + 236], [x, y + 220]], '#f4d35e'), polygon([[x + 70, y + 220], [x + 180, y + 220], [x + 240, y + 262], [x + 90, y + 262]], '#f4d35e')]
        : [rect(x, y, 180, 220, fill), disc(x + 150, y + 118, 11, '#f7f4ec'), rect(x + 36, y + 32, 108, 56, '#f7f4ec33')];
    }),
  ],
  // A cactus that sends.
  cactus: () => [
    sky('#f2a65a'),
    disc(500, 700, 330, '#f7c948'),
    [180, 260].flatMap(radius => [-1, 1].map(side => curve(`M${500 + side * (150 + radius * 0.75)},${800 - radius * 0.66}A${radius},${radius} 0 0 ${side > 0 ? 1 : 0} ${500 + side * (150 + radius * 0.75)},${800 + radius * 0.66}`, '#c8452f', 18))),
    rect(0, 1090, 1000, 410, '#a63d2f'),
    polygon([[0, 1090], [420, 1090], [300, 1010], [120, 1010]], '#c8573a'),
    polygon([[640, 1090], [1000, 1090], [1000, 960], [760, 960]], '#c8573a'),
    `<rect x="440" y="600" width="120" height="560" rx="60" fill="#2d6a4f"/>`,
    curve('M340,740v90q0,60 60,60h60', '#2d6a4f', 80),
    curve('M660,680v110q0,60 -60,60h-60', '#2d6a4f', 80),
  ],
  // A flower for a moon over a street of lit houses.
  moonflower: () => [
    sky('#2c1f4a'),
    range(8).map(petal => turned(petal * 45, `<ellipse cx="500" cy="500" rx="62" ry="150" fill="#cdb7f0"/>`, 500, 640)),
    disc(500, 640, 92, '#f4d35e'),
    [[40, 960, 200, '#5b3f8c'], [260, 880, 220, '#7a4fa3'], [500, 980, 190, '#4b3577'], [710, 900, 250, '#6a4798']].map(([x, y, width, fill], house) => [
      polygon([[x - 16, y], [x + width / 2, y - 110], [x + width + 16, y]], '#1c1433'),
      rect(x, y, width, 1500 - y, fill),
      range(3).map(row => range(2).map(column => rect(x + width * (0.17 + column * 0.42), y + 60 + row * 130, width * 0.24, 72, (row + column + house) % 3 ? '#f4d35e' : '#1c1433'))),
    ]),
  ],
  // A diner's counter in orbit.
  kitchen: () => [
    sky('#10263d'),
    range(40).map(index => disc((index * 277) % 1000, (index * 191) % 1000, 3 + index % 3 * 2, '#8fd3c8')),
    ring(500, 760, 330, '#f2714f', 40),
    disc(500, 760, 210, '#f3ead7'),
    path('M330,760a170,170 0 0 1 340,0z', '#f4b942'),
    disc(500, 760, 60, '#f2714f'),
    turned(-28, `<rect x="820" y="520" width="26" height="480" rx="13" fill="#f3ead7"/>`, 830, 760),
    rect(0, 1240, 1000, 260, '#1f5f74'),
  ],
  // Four windows with four kinds of weather.
  weatherRoom: () => [
    sky('#dfe7ef'),
    [[170, 440, '#5aa9d6'], [520, 440, '#22324f'], [170, 790, '#8b98ab'], [520, 790, '#f2a65a']].map(([x, y, fill]) => rect(x, y, 310, 310, fill)),
    disc(325, 595, 80, '#f4d35e'),
    path('M610,560a90,90 0 1 0 110,110a100,100 0 0 1 -110,-110z', '#f3ead7'),
    range(6).map(index => stroke(215 + index * 46, 850 + (index % 2) * 60, 200 + index * 46, 960 + (index % 2) * 60, '#f3ead7', 12)),
    curve('M560,960q60,-60 120,0t120,0', '#c8452f', 20),
    curve('M560,1030q60,-60 120,0t120,0', '#c8452f', 20),
    rect(0, 1240, 1000, 260, '#3b4a63'),
  ],
  // A street's signs, each a plain shape.
  signalStreet: () => [
    sky('#f2714f'),
    [[220, 640, 1500], [500, 520, 1500], [780, 700, 1500]].map(([x, top, bottom]) => rect(x - 12, top, 24, bottom - top, '#2b2320')),
    polygon([[220, 420], [350, 640], [90, 640]], '#f4d35e'),
    disc(500, 520, 150, '#f3ead7'),
    rect(400, 498, 200, 44, '#d23f3f'),
    turned(45, rect(680, 600, 200, 200, '#2f7f8f'), 780, 700),
    rect(0, 1120, 1000, 380, '#a63d2f'),
    range(4).map(index => rect(60 + index * 250, 1260, 150, 30, '#f4d35e')),
  ],
};

// Title, year, minutes, plot, design, the ink of the title and where it stands on the poster.
const films = [
  ['A Fox in the Signal Box', 2011, 88, 'A retired signalman finds a fox asleep on his levers, and the branch line that nobody uses any more runs on time again.', 'fox', '#2b2320', 'top'],
  ['Cactus Frequency', 1998, 91, 'Two sisters inherit a desert radio station with one listener, who calls in every night and never says who she is.', 'cactus', '#5a1f16', 'top'],
  ['Echoes of Granite', 2013, 82, 'Four climbers return to the wall they gave up twenty years ago. A film about patience, ropes and very cold coffee.', 'granite', '#3f2a1c', 'top'],
  ['Last Ferry to Solvik', 2005, 109, 'The last crossing of the year leaves with eleven passengers on the list and twelve cups on the table.', 'ferry', '#f3ead7', 'bottom'],
  ['Midwinter Tram', 2020, 101, 'On the longest night of the year, line 9 stops at a station that is on no map.', 'tram', '#22324f', 'bottom'],
  ['Moonflower Street', 2024, 84, 'Every house on the street grows one flower that opens at night. This year there are two in front of number six.', 'moonflower', '#f4d35e', 'top'],
  ['Nine Quiet Satellites', 2022, 118, 'Nine old satellites stop sending on the same day. A night-shift engineer is the only one who listens for longer.', 'satellites', '#f3ead7', 'top'],
  ['Red Kite, Blue Field', 2014, 94, 'A summer, a kite and a field that belongs to both of the families who no longer speak.', 'kite', '#264478', 'top'],
  ['Saltwater Arithmetic', 2016, 97, 'A mathematics teacher moves to an island with three pupils and learns to count in tides.', 'arithmetic', '#0f6f72', 'top'],
  ['The Lighthouse Census', 2019, 104, 'A clerk sails from light to light to count the people who live there, and finds one more at every stop.', 'lighthouse', '#f3ead7', 'bottom'],
  ['The Orchard Machine', 2023, 126, 'Somewhere between the ninth and the tenth row of apple trees, something has been running since 1961.', 'orchard', '#1f4d2c', 'top'],
  ['The Paper Cartographer', 2008, 112, 'She draws maps of towns that do not exist, until a stranger comes back from one of them.', 'cartographer', '#3c2a12', 'top'],
  ['Twelve Doors Down', 2021, 96, 'A courier with the wrong address meets a whole corridor of neighbors who have all been waiting for a parcel.', 'doors', '#2b2320', 'top'],
  ['Umbrella Weather', 2018, 99, 'They swap umbrellas by mistake, four times, in one wet week in April.', 'umbrellas', '#22324f', 'bottom'],
].map(([title, year, minutes, plot, design, ink, place]) => ({ title, year, minutes, plot, design, ink, place }));

// Title, year, plot, design, ink, place, and the episodes of each season as a title and minutes.
const series = [
  ['Low Orbit Kitchen', 2023, 'The only restaurant above the clouds has nine seats, one cook and a delivery problem.', 'kitchen', '#f3ead7', 'top', [
    [['Docking for Dinner', 24], ['Soup in Free Fall', 23], ['The Critic', 26], ['Salt Shortage', 24], ['A Table for Nobody', 25], ['Reentry', 29]],
  ]],
  ['Signal Street', 2021, 'One street, three shops, and a set of traffic lights with a mind of its own.', 'signalStreet', '#2b2320', 'top', [
    [['Amber', 42], ['The Long Red', 44], ['Right of Way', 41], ['Roundabout', 43], ['One Way In', 45], ['All Green', 48]],
    [['Detour', 44], ['Night Crossing', 43], ['Closed Lane', 42], ['Yield', 47]],
  ]],
  ['The Weather Room', 2018, 'Four forecasters share an office without windows and disagree about tomorrow.', 'weatherRoom', '#22324f', 'top', [
    [['Partly Cloudy', 31], ['A Chance of Everything', 30], ['Low Pressure', 32], ['The Fog Desk', 29], ['Outlook', 34]],
  ]],
].map(([title, year, plot, design, ink, place, seasons]) => ({
  title, year, plot, design, ink, place, seasons: seasons.map(episodes => episodes.map(([name, minutes]) => ({ title: name, minutes }))),
}));

// The invented cast of a film, as a name and a part. The provider's numbers a credit needs are
// made up as well, and no provider is asked about them.
const casts = {
  'The Orchard Machine': [
    ['Hanne Villadsen', 'Gudrun'], ['Torben Askholm', 'The mechanic'], ['Ulla Krogsgaard', 'Aunt Gerda'], ['Mogens Bisgaard', 'Per'],
    ['Asta Lindegaard', 'The surveyor'], ['Svend Aage Riis', 'Old Niels'], ['Lone Dalsgaard', 'Young Gudrun'], ['Flemming Storgaard', 'The neighbor'],
  ],
};

/** The film of the library that exists: its credit, and the seconds of the frames its poster and its backdrop show. */
export const BIG_BUCK_BUNNY = {
  title: 'Big Buck Bunny',
  year: 2008,
  minutes: 10,
  plot: 'A large and gentle rabbit starts the day with flowers, an apple and a butterfly. Three small rodents spoil it, and he decides to do something about them.',
  tagline: 'The open movie of the Blender Foundation, CC BY 3.0',
  posterFrame: 66,
  backdropFrame: 132,
};

const drawn = entry => ({ ...entry, cast: (casts[entry.title] ?? []).map(([name, role], index) => ({ name, role, id: 990001 + index })), art: posters[entry.design]().flat(Infinity).join('') });

/** The whole film library: the invented films and series, each with its poster's drawing as SVG shapes. */
export function buildFilmManifest() {
  return { films: films.map(drawn), series: series.map(drawn) };
}
