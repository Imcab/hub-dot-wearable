// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca

#ifndef WEAR_DETECT_HPP
#define WEAR_DETECT_HPP

#include <stdint.h>

// Decide si la placa esta puesta, sin boton de encendido: cada placa le pasa la evidencia de
// su propio sensor (el hub: luz IR reflejada por la piel en el MAX30102; el dot: temperatura
// de piel en el TMP117). Mientras no este puesta no se manda nada a la base ni al dashboard.
//
// La evidencia tiene que sostenerse un tiempo antes de cambiar de estado, para que un roce,
// mover la correa o abrir el brazo no la prendan y apaguen a cada rato:
//   - ON_MS seguidos con evidencia  -> puesta
//   - OFF_MS seguidos sin evidencia -> quitada
// Arranca como "no puesta": nada sale hasta que el sensor lo confirme.
class WearDetector {
public:
    WearDetector(uint32_t on_ms, uint32_t off_ms) : on_ms_(on_ms), off_ms_(off_ms) {}

    // evidence = la lectura actual parece "puesta". Devuelve true si el estado cambio
    bool update(bool evidence, int64_t now_ms)
    {
        if (evidence == worn_) {
            since_ms_ = -1; // la evidencia coincide con el estado: nada pendiente
            return false;
        }
        if (since_ms_ < 0) since_ms_ = now_ms; // empieza a contar el cambio
        if (now_ms - since_ms_ < (worn_ ? off_ms_ : on_ms_)) return false;
        worn_ = evidence;
        since_ms_ = -1;
        return true;
    }

    bool worn() const { return worn_; }

private:
    uint32_t on_ms_;
    uint32_t off_ms_;
    bool worn_ = false;
    int64_t since_ms_ = -1; // desde cuando la evidencia contradice el estado; -1 = no la contradice
};

#endif
