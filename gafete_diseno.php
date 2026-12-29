<?php
if (empty($person)) { http_response_code(403); exit; }
$logo=static function(int $x,int $y,float $scale): void { ?>
<g transform="translate(<?=$x?> <?=$y?>) scale(<?=$scale?>)">
<g class="tv-art">
<path fill="#3c3c3e" d="M1 0H31L30 5H21L17 28H10L14 5H0ZM23 7H30L25 33L33 19H39L26 40H17Z"/>
<path fill="#ed1c2c" d="M28 39L36 22H49L47 7L42 1L48 2L54 11L69 14L74 23L82 26L84 29V39H77A7 7 0 0 0 63 39Z"/>
<path fill="#d9d9d9" d="M56 16L67 18L70 23H58Z"/>
<circle cx="70" cy="39" r="5.6" fill="#ed1c2c"/>
<g fill="#3c3c3e" font-family="Arial Black,Arial" font-weight="1000" font-style="italic">
<text x="7" y="52" font-size="7" textLength="73" lengthAdjust="spacingAndGlyphs" letter-spacing="2">TRANSPORTES</text>
<text x="6" y="65" font-size="14" textLength="74" lengthAdjust="spacingAndGlyphs" letter-spacing="1">VALADEZ</text></g></g>
<image class="tv-logo" width="85" height="66" visibility="hidden"/>
</g><?php }; ?>
<div id="gafete" class="pair">
<svg class="front" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 308 490" preserveAspectRatio="none" role="img" aria-label="Frente del gafete">
<defs><clipPath id="fc"><rect x="1" y="1" width="306" height="488" rx="19"/></clipPath></defs>
<g clip-path="url(#fc)">
<rect width="308" height="490" fill="#d9d9d9"/>
<path fill="#3c3c3e" d="M0 0H96V490H0Z"/>
<path fill="#c5232e" d="M0 0H74L37 77ZM96 358V490H68L84 443Z"/>
<path fill="#ec606c" d="M0 0H15L55 112L0 247ZM96 357V413L84 445L76 423Z"/>
<g id="vertical" fill="white" font-weight="1000" font-family="Arial Black,Arial" font-style="italic" text-anchor="middle" font-size="16"></g>
<?php $logo(154,17,1); ?>
<g text-anchor="middle" font-size="9.3">
<text x="201" y="102">POLÍTICA DE CALIDAD</text>
<text x="201" y="123">"En Transportes Valadez estamos</text>
<text x="201" y="133">comprometidos en brindar un servicio</text>
<text x="201" y="144">responsable, confiable y puntual en el traslado</text>
<text x="201" y="154">de materiales, de forma segura e íntegra para</text>
<text x="201" y="165">la plena satisfacción de nuestros clientes</text>
<text x="201" y="175">mejorando de manera continua nuestros</text>
<text x="201" y="186">procesos, dando cumplimiento a la legislación</text>
<text x="201" y="196">aplicable"</text></g>
<g font-size="9"><text x="109" y="216">TV-PG-7.1.2-R05</text><text x="237" y="216">Fecha de Rev:</text><text x="237" y="227">Rev:00</text></g>
<rect x="155" y="244" width="91" height="117" fill="#bbb"/>
<rect x="159" y="241" width="85" height="114" fill="#fff" stroke="red" stroke-width="3"/>
<text x="201" y="300" text-anchor="middle" font-size="10" fill="#777">FOTO</text>
<image id="portrait" x="160" y="242" width="83" height="112" preserveAspectRatio="xMidYMid slice"/>
<text id="employee-name" x="201" y="376" text-anchor="middle" font-size="10" data-bind="empleado" data-max="198"/>
<text x="201" y="400" text-anchor="middle" font-size="9" font-weight="bold" data-bind="departamento" data-max="193"/>
<g font-size="12"><text x="117" y="423">Nº NOM: <tspan data-bind="numero" data-max="126"/></text>
<text x="117" y="437">R.F.C: <tspan data-bind="rfc" data-max="134"/></text>
<text x="117" y="451">N.S.S: <tspan data-bind="nss" data-max="134"/></text></g></g>
<rect x="1" y="1" width="306" height="488" rx="19" fill="none" stroke="black" stroke-width="2"/>
</svg>
<svg class="back" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 308 490" preserveAspectRatio="none" role="img" aria-label="Reverso del gafete">
<defs><clipPath id="bc"><rect x="1" y="1" width="306" height="488" rx="19"/></clipPath></defs>
<g clip-path="url(#bc)">
<rect width="308" height="490" fill="#d9d9d9"/>
<path fill="#3c3c3e" d="M0 0H308V89ZM0 347L308 435V490H0Z"/>
<path fill="#ec606c" d="M147 41L203 20L264 30L308 10V89L184 66L190 53ZM0 346L128 369L117 375L155 385L104 403L49 402L0 427Z"/>
<path fill="#c5232e" d="M203 20L264 30L184 67ZM49 405L123 370L104 414Z"/>
<?php $logo(6,29,.75); ?>
<g font-size="10">
<text x="12" y="101" font-weight="bold">MISIÓN</text>
<text x="12" y="113">Brindar servicio logístico integral de calidad</text>
<text x="12" y="124" textLength="285" lengthAdjust="spacingAndGlyphs">confiable buscando siempre la satisfacción de nuestros clientes.</text>
<text x="12" y="147" font-weight="bold">VISIÓN</text>
<text x="12" y="159">Ser la empresa líder en el sector de transporte de carga y</text>
<text x="12" y="170">logística terrestre, consolidándonos, como la alternativa más</text>
<text x="12" y="181">confiable, de nuestros clientes.</text>
<text x="12" y="203" font-weight="bold">VALORES</text>
<text x="25" y="222">- Servicio</text><text x="110" y="222">- Responsabilidad</text><text x="220" y="222">- Honestidad</text>
<text x="25" y="233">- Compromiso</text><text x="110" y="233">- Profesionalismo</text><text x="220" y="233">- Seguridad</text>
<text x="25" y="244">- Lealtad</text><text x="110" y="244">- Comunicación</text>
<g font-weight="bold"><text x="77" y="266">INFORMACIÓN ADICIONAL</text>
<text x="15" y="289">Grupo Sanguíneo:</text>
<text x="27" y="306">Llamar en caso</text><text x="27" y="318">de emergencia:</text>
<text x="55" y="334">Teléfono:</text><text x="212" y="401">Capital Humano</text></g></g>
<g font-size="8.5" text-anchor="middle"><text x="194" y="285" data-bind="sangre" data-max="152"/>
<text x="194" y="314" data-bind="contacto" data-max="152"/>
<text x="194" y="334" data-bind="telefono" data-max="152"/></g>
<path d="M117 292H272M117 318H272M117 337H272M194 387H295" fill="none" stroke="#000" stroke-width="2"/></g>
<rect x="1" y="1" width="306" height="488" rx="19" fill="none" stroke="black" stroke-width="2"/>
</svg></div>
