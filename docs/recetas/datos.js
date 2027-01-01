/*
 * Datos de ejemplo del diseño de recetas. Costos y existencias FICTICIOS.
 * Los usan las vistas (vistas.html) y la prueba de la migración, para que los números sean los mismos.
 *
 *   base      unidad en que se guarda la existencia: UNIDAD, G (gramos) o ML (mililitros)
 *   compra    cómo se compra: [nombre, unidades, unidad, precio sin ISV en L]
 *   hay       existencia, en la unidad "ver"
 *   receta    [ingrediente, cantidad, unidad, % que se pierde al limpiar]
 *   rinde     solo preparaciones: cuánto sale por tanda
 */
window.DATOS = {
  "unidades": {
    "u":     {"base": "UNIDAD", "factor": 1,             "nombre": "unidad"},
    "g":     {"base": "G",      "factor": 1,             "nombre": "gramo"},
    "oz":    {"base": "G",      "factor": 28.349523125,  "nombre": "onza"},
    "lb":    {"base": "G",      "factor": 453.59237,     "nombre": "libra"},
    "kg":    {"base": "G",      "factor": 1000,          "nombre": "kilo"},
    "ml":    {"base": "ML",     "factor": 1,             "nombre": "mililitro"},
    "oz fl": {"base": "ML",     "factor": 29.5735295625, "nombre": "onza líquida"},
    "litro": {"base": "ML",     "factor": 1000,          "nombre": "litro"},
    "galón": {"base": "ML",     "factor": 3785.411784,   "nombre": "galón"}
  },
  "productos": [
    {"sku": "ING-PAN", "nombre": "Pan de hamburguesa",  "tipo": "INGREDIENTE", "ver": "u",  "compra": [["Bolsa de 8", 8, "u", 40]], "hay": 38, "minimo": 24},
    {"sku": "ING-CAR", "nombre": "Carne molida",        "tipo": "INGREDIENTE", "ver": "lb", "compra": [["Caja 24 lb", 24, "lb", 2280], ["Libra", 1, "lb", 95]], "hay": 26.5, "minimo": 10},
    {"sku": "ING-POL", "nombre": "Pechuga de pollo",    "tipo": "INGREDIENTE", "ver": "lb", "compra": [["Libra", 1, "lb", 52]], "hay": 18, "minimo": 8},
    {"sku": "ING-ALI", "nombre": "Alita de pollo",      "tipo": "INGREDIENTE", "ver": "u",  "compra": [["Bolsa de 50", 50, "u", 225]], "hay": 180, "minimo": 100},
    {"sku": "ING-QUE", "nombre": "Queso en lonja",      "tipo": "INGREDIENTE", "ver": "u",  "compra": [["Paquete de 50", 50, "u", 160]], "hay": 92, "minimo": 50},
    {"sku": "ING-LEC", "nombre": "Lechuga",             "tipo": "INGREDIENTE", "ver": "lb", "compra": [["Libra", 1, "lb", 18]], "hay": 4, "minimo": 5},
    {"sku": "ING-TOM", "nombre": "Tomate",              "tipo": "INGREDIENTE", "ver": "lb", "compra": [["Libra", 1, "lb", 16]], "hay": 12, "minimo": 6},
    {"sku": "ING-PAP", "nombre": "Papa",                "tipo": "INGREDIENTE", "ver": "lb", "compra": [["Saco 50 lb", 50, "lb", 1000], ["Libra", 1, "lb", 20]], "hay": 64, "minimo": 50},
    {"sku": "ING-ACE", "nombre": "Aceite",              "tipo": "INGREDIENTE", "ver": "litro", "compra": [["Bidón 20 litros", 20, "litro", 1600]], "hay": 11, "minimo": 10},
    {"sku": "ING-BBQ", "nombre": "Salsa BBQ",           "tipo": "INGREDIENTE", "ver": "lb", "compra": [["Cubeta 10 lb", 10, "lb", 280]], "hay": 9.5, "minimo": 5},
    {"sku": "ING-MAY", "nombre": "Mayonesa",            "tipo": "INGREDIENTE", "ver": "lb", "compra": [["Cubeta 8 lb", 8, "lb", 240]], "hay": 11, "minimo": 6},
    {"sku": "ING-KET", "nombre": "Kétchup",             "tipo": "INGREDIENTE", "ver": "lb", "compra": [["Bolsa 5 lb", 5, "lb", 100]], "hay": 7, "minimo": 4},
    {"sku": "ING-PEP", "nombre": "Pepinillo",           "tipo": "INGREDIENTE", "ver": "oz", "compra": [["Frasco 2 lb", 2, "lb", 80]], "hay": 5, "minimo": 16},
    {"sku": "ING-REF", "nombre": "Refresco de máquina", "tipo": "INGREDIENTE", "ver": "galón", "compra": [["Caja 5 galones", 5, "galón", 160]], "hay": 13, "minimo": 5},
    {"sku": "ING-VAM", "nombre": "Vaso mediano",        "tipo": "INGREDIENTE", "ver": "u",  "compra": [["Paquete de 50", 50, "u", 75]], "hay": 140, "minimo": 100},
    {"sku": "ING-VAG", "nombre": "Vaso grande",         "tipo": "INGREDIENTE", "ver": "u",  "compra": [["Paquete de 50", 50, "u", 100]], "hay": 85, "minimo": 50},
    {"sku": "ING-CAJ", "nombre": "Caja de cartón",      "tipo": "INGREDIENTE", "ver": "u",  "compra": [["Paquete de 100", 100, "u", 120]], "hay": 210, "minimo": 100},
    {"sku": "ING-BOL", "nombre": "Bolsa para papas",    "tipo": "INGREDIENTE", "ver": "u",  "compra": [["Paquete de 200", 200, "u", 120]], "hay": 320, "minimo": 100},

    {"sku": "PRE-SAL", "nombre": "Salsa de la casa",    "tipo": "PREPARACION", "ver": "oz", "rinde": [80, "oz"], "hay": 44, "minimo": 40,
      "receta": [["ING-MAY", 3, "lb", 0], ["ING-KET", 1.5, "lb", 0], ["ING-PEP", 8, "oz", 0]]},

    {"sku": "HAM-CLA", "nombre": "Hamburguesa Clásica",  "tipo": "VENTA", "categoria": "Hamburguesas", "precio": 120,
      "receta": [["ING-PAN", 1, "u", 0], ["ING-CAR", 4, "oz", 0], ["ING-QUE", 1, "u", 0], ["ING-LEC", 1, "oz", 10], ["ING-TOM", 1.5, "oz", 0], ["PRE-SAL", 1, "oz", 0], ["ING-CAJ", 1, "u", 0]]},
    {"sku": "HAM-DOB", "nombre": "Hamburguesa Doble",    "tipo": "VENTA", "categoria": "Hamburguesas", "precio": 165,
      "receta": [["ING-PAN", 1, "u", 0], ["ING-CAR", 8, "oz", 0], ["ING-QUE", 2, "u", 0], ["ING-LEC", 1, "oz", 10], ["ING-TOM", 1.5, "oz", 0], ["PRE-SAL", 1, "oz", 0], ["ING-CAJ", 1, "u", 0]]},
    {"sku": "HAM-POL", "nombre": "Hamburguesa de Pollo", "tipo": "VENTA", "categoria": "Hamburguesas", "precio": 130,
      "receta": [["ING-PAN", 1, "u", 0], ["ING-POL", 5, "oz", 0], ["ING-LEC", 1, "oz", 10], ["ING-TOM", 1.5, "oz", 0], ["PRE-SAL", 1, "oz", 0], ["ING-CAJ", 1, "u", 0]]},
    {"sku": "ALI-6",   "nombre": "Alitas BBQ (6)",       "tipo": "VENTA", "categoria": "Pollo", "precio": 150,
      "receta": [["ING-ALI", 6, "u", 0], ["ING-BBQ", 2, "oz", 0], ["ING-CAJ", 1, "u", 0]]},
    {"sku": "PAP-MED", "nombre": "Papas Medianas",       "tipo": "VENTA", "categoria": "Acompañantes", "precio": 45,
      "receta": [["ING-PAP", 6, "oz", 25], ["ING-ACE", 5, "ml", 0], ["ING-BOL", 1, "u", 0]]},
    {"sku": "PAP-GRA", "nombre": "Papas Grandes",        "tipo": "VENTA", "categoria": "Acompañantes", "precio": 60,
      "receta": [["ING-PAP", 9, "oz", 25], ["ING-ACE", 8, "ml", 0], ["ING-BOL", 1, "u", 0]]},
    {"sku": "ARO-CEB", "nombre": "Aros de Cebolla",      "tipo": "VENTA", "categoria": "Acompañantes", "precio": 55, "receta": []},
    {"sku": "POL-2PZ", "nombre": "Pollo Frito 2 piezas", "tipo": "VENTA", "categoria": "Pollo", "precio": 135, "receta": []},
    {"sku": "REF-MED", "nombre": "Refresco Mediano",     "tipo": "VENTA", "categoria": "Bebidas", "precio": 35,
      "receta": [["ING-VAM", 1, "u", 0], ["ING-REF", 12, "oz fl", 0]]},
    {"sku": "REF-GRA", "nombre": "Refresco Grande",      "tipo": "VENTA", "categoria": "Bebidas", "precio": 45,
      "receta": [["ING-VAG", 1, "u", 0], ["ING-REF", 20, "oz fl", 0]]},
    {"sku": "AGU-500", "nombre": "Agua 500 ml",          "tipo": "VENTA", "categoria": "Bebidas", "precio": 25, "ver": "u", "compra": [["Caja de 24", 24, "u", 216]], "hay": 60, "minimo": 24},
    {"sku": "CER-NAC", "nombre": "Cerveza Nacional",     "tipo": "VENTA", "categoria": "Cervezas", "precio": 55, "isv": 18, "ver": "u", "compra": [["Caja de 24", 24, "u", 672]], "hay": 20, "minimo": 24}
  ],
  "combo": {
    "nombre": "Combo 6 Alitas", "precio": 185,
    "grupos": [
      {"nombre": "Alitas",      "opciones": [["ALI-6", 0]]},
      {"nombre": "Acompañante", "opciones": [["PAP-MED", 0], ["PAP-GRA", 15], ["ARO-CEB", 10]]},
      {"nombre": "Bebida",      "opciones": [["REF-MED", 0], ["REF-GRA", 10], ["AGU-500", 0]]}
    ]
  },
  "vendidos": {"HAM-CLA": 412, "HAM-DOB": 186, "HAM-POL": 143, "ALI-6": 228, "PAP-MED": 365, "PAP-GRA": 171, "REF-MED": 390, "REF-GRA": 204, "ARO-CEB": 74, "POL-2PZ": 96},
  "mermas": [["HAM-CLA", 3, "u", "Plato devuelto"], ["ING-LEC", 2.5, "lb", "Vencida"], ["ING-CAR", 1.5, "lb", "Se dañó en la refrigeradora"], ["ALI-6", 1, "u", "Cliente se fue sin pagar"]],
  "conteo": {"ING-PAN": 38, "ING-CAR": 24, "ING-ALI": 168, "ING-QUE": 90, "ING-PAP": 65},
  "compra": [["ING-CAR", 0, 2, 2280, "EXE"], ["ING-PAN", 0, 5, 40, "G15"], ["ING-MAY", 0, 1, 240, "G15"]],
  "mesa": [["HAM-CLA", 2], ["ALI-6", 1], ["PAP-MED", 1], ["CER-NAC", 3]]
};
