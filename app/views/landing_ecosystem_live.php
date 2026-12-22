<?php
/** Hero of the home page (docs/landing.md#hero-the-ecosystem-scene): the rack lights and the five monitors,
 *  drawn over ecosystem-scene.webp, where the racks are dark and the screens empty. Styles: home-hero.css.
 *  Rack lights are in the picture's 1487×770 coordinates, in six groups that blink out of step. The monitors
 *  are drawn on enlarged crops of the picture, brought back to size by each group's transform. */
$hxLeds = [
      'M520.3 160.6h1.6M515.3 167.6h1.6M559.8 171.1h1.6M550.6 173.1h1.6M521.6 206.9h1.6M563.8 208.9h1.6M484.3 210.4h1.6M480.3 211.1h1.6M554.8 211.4h1.6M211.8 221.1h1.6M213.3 221.1h1.6M484.3 230.9h1.6M217.8 235.4h1.6M518.3 240.9h1.6M518.6 246.1h1.6',
      'M550.6 159.1h1.6M515.6 161.4h1.6M524.1 166.1h1.6M480.1 177.1h1.6M550.6 179.6h1.6M514.8 181.6h1.6M276.3 204.9h1.6M200.3 219.1h1.6M522.1 220.6h1.6M514.8 222.4h1.6M518.8 227.6h1.6M558.6 235.6h1.6M207.1 237.4h1.6M514.6 247.1h1.6',
      'M484.3 169.1h1.6M487.6 174.9h1.6M556.3 178.6h1.6M514.6 188.4h1.6M487.8 188.6h1.6M550.8 199.1h1.6M514.8 202.4h1.6M268.1 211.1h1.6M488.6 216.1h1.6M484.1 217.4h1.6M551.1 219.1h1.6M526.1 219.4h1.6M514.8 228.9h1.6M558.3 229.9h1.6M523.3 245.1h1.6M198.6 284.9h1.6',
      'M558.3 151.1h1.6M557.8 157.9h1.6M485.1 189.1h1.6M561.8 189.6h1.6M480.1 190.9h1.6M558.1 190.9h1.6M553.6 198.6h1.6M488.3 208.9h1.6M550.8 212.9h1.6M208.6 217.4h1.6M480.1 218.4h1.6M480.3 231.1h1.6M564.3 235.1h1.6M490.3 235.6h1.6M550.8 237.6h1.6M523.1 239.1h1.6M484.6 251.6h1.6M485.1 255.1h1.6M480.3 256.9h1.6M200.1 324.6h1.6',
      'M554.1 152.9h1.6M554.1 158.9h1.6M480.1 170.1h1.6M554.1 172.6h1.6M484.6 175.4h1.6M522.1 180.6h1.6M487.8 195.6h1.6M484.3 196.9h1.6M480.1 197.4h1.6M563.3 216.4h1.6M558.3 217.1h1.6M260.3 226.9h1.6M490.1 228.9h1.6M551.6 231.4h1.6M200.3 238.9h1.6M200.3 242.9h1.6M479.8 252.9h1.6M200.1 262.6h1.6',
      'M562.6 150.6h1.6M550.3 153.1h1.6M525.8 159.1h1.6M520.3 166.9h1.6M491.8 167.1h1.6M522.1 186.6h1.6M550.6 192.6h1.6M521.3 200.9h1.6M526.3 205.9h1.6M514.6 208.6h1.6M218.3 215.1h1.6M212.6 216.9h1.6M208.1 220.9h1.6M200.3 223.1h1.6M522.1 226.9h1.6M212.1 236.9h1.6M556.1 236.9h1.6M484.3 237.9h1.6M480.3 238.6h1.6M199.6 259.1h1.6',
];
?>
<g class="hx-leds"><?php foreach ($hxLeds as $n => $d): ?><path style="--n:<?= $n ?>" d="<?= $d ?>"/><?php endforeach; ?></g>
<g class="hx-screens" transform="translate(670 190) scale(.142857)">
  <g><path class="hx-line" d="M115 512 183 497M115 560 165 552"/><path class="hx-bar" style="--n:0" d="M133 658V600"/><path class="hx-bar" style="--n:1" d="M175 646V572"/><path class="hx-bar" style="--n:2" d="M217 638V540"/><path class="hx-bar" style="--n:3" d="M260 628V490"/></g>
  <g><path class="hx-type" style="--n:0" d="M398 324 693 308" pathLength="100"/><path class="hx-type" style="--n:1" d="M398 379 693 362" pathLength="100"/><path class="hx-type" style="--n:2" d="M398 434 693 417" pathLength="100"/><path class="hx-type" style="--n:3" d="M398 485 582 473" pathLength="100"/><path class="hx-type" style="--n:4" d="M398 535 560 525" pathLength="100"/></g>
  <clipPath id="hxMainScreen"><path d="M836 158 1342 262 1338 708 836 600Z"/></clipPath>
  <g clip-path="url(#hxMainScreen)">
    <path class="hx-scan" d="M836 158 1342 262V332L836 228Z"/>
    <g class="hx-trace"><path d="M1035 325V285L1025 270"/><path d="M1078 330V275"/><path d="M1123 338V300L1137 290"/><path d="M1037 530V570L1027 582"/><path d="M1077 540V590"/><path d="M1123 550V603"/><path d="M985 354 965 346 930 305"/><path d="M985 380 940 375"/><path d="M985 414 903 402"/><path d="M985 462 935 457"/><path d="M985 488 950 492 930 515"/><path d="M1175 395 1205 398 1240 375"/><path d="M1175 432 1210 435"/><path d="M1175 460 1250 468"/><path d="M1175 490 1212 495"/><path d="M1175 518 1195 523 1235 565"/></g>
    <g class="hx-trace-flow"><path style="--n:0" d="M1035 325V285L1025 270" pathLength="100"/><path style="--n:1" d="M1078 330V275" pathLength="100"/><path style="--n:2" d="M1123 338V300L1137 290" pathLength="100"/><path style="--n:3" d="M1037 530V570L1027 582" pathLength="100"/><path style="--n:4" d="M1077 540V590" pathLength="100"/><path style="--n:0" d="M1123 550V603" pathLength="100"/><path style="--n:1" d="M985 354 965 346 930 305" pathLength="100"/><path style="--n:2" d="M985 380 940 375" pathLength="100"/><path style="--n:3" d="M985 414 903 402" pathLength="100"/><path style="--n:4" d="M985 462 935 457" pathLength="100"/><path style="--n:0" d="M985 488 950 492 930 515" pathLength="100"/><path style="--n:1" d="M1175 395 1205 398 1240 375" pathLength="100"/><path style="--n:2" d="M1175 432 1210 435" pathLength="100"/><path style="--n:3" d="M1175 460 1250 468" pathLength="100"/><path style="--n:4" d="M1175 490 1212 495" pathLength="100"/><path style="--n:0" d="M1175 518 1195 523 1235 565" pathLength="100"/></g>
    <path class="hx-chip" d="M1002 330 1158 348Q1170 350 1170 362V536Q1170 550 1156 547L1002 522Q990 519 990 506V342Q990 329 1002 330Z"/>
    <path class="hx-chip-core" d="M1042 396 1112 404V478L1042 468Z"/>
  </g>
  <g><path class="hx-line" d="M1435 437 1600 497M1437 490 1535 530M1427 665 1620 745"/><path class="hx-bar is-thin" style="--n:0" d="M1443 655V552"/><path class="hx-bar is-thin" style="--n:1" d="M1480 664V562"/><path class="hx-bar is-thin" style="--n:2" d="M1523 688V585"/><path class="hx-bar is-thin" style="--n:3" d="M1567 703V548"/><path class="hx-bar is-thin" style="--n:4" d="M1605 718V515"/></g>
</g>
<g class="hx-screens" transform="translate(815 515) scale(.083333)">
  <g class="hx-call"><path class="is-cord" d="M400 420C410 510 480 600 570 630"/><path class="is-ends" d="M400 398 424 436M545 606 584 632"/></g>
  <path class="hx-ringing" d="M505 425Q570 460 580 535"/><path class="hx-ringing" style="--n:1" d="M525 340Q660 400 680 545"/>
</g>
