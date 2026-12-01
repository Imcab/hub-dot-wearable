// Hub and dot 2026
// Imad Jared Cabrera Trejo
// Melissa Moreno Franca

#ifndef TILT_HPP
#define TILT_HPP

#include <math.h>

// Inclinacion del torso para el nivel del dashboard (placa dot, MPU6050).
//
// Filtra la gravedad del acelerometro y mide cuanto se aparta de una postura de referencia,
// en dos direcciones perpendiculares: "lado" y "frente". La referencia se toma cuando la
// placa se pone (setReference), asi que no importa como quede orientada en la axila, igual
// que en FallDetector. Si la persona se la pone acostada, la referencia sera acostada.
class TiltEstimator {
public:
    explicit TiltEstimator(float sample_rate_hz, float tau_s = 0.3f)
        : alpha_(1.0f / (1.0f + tau_s * sample_rate_hz)),
          settle_n_((int)(sample_rate_hz * 0.5f)) {}   // 0.5 s de muestras antes de confiar en el filtro

    // Una muestra en g
    void addSample(float ax, float ay, float az)
    {
        if (n_ < settle_n_) n_++;
        if (!init_) { g_[0] = ax; g_[1] = ay; g_[2] = az; init_ = true; return; }
        g_[0] += alpha_ * (ax - g_[0]);
        g_[1] += alpha_ * (ay - g_[1]);
        g_[2] += alpha_ * (az - g_[2]);
    }

    // La postura actual pasa a ser "derecho" (0, 0)
    bool setReference()
    {
        float r[3] = {g_[0], g_[1], g_[2]};
        if (!settled() || !normalize(r)) return false;
        // e1: el eje X de la placa sin su parte vertical; si X apunta casi vertical, el eje Y
        float e1[3] = {1, 0, 0};
        if (fabsf(r[0]) > 0.9f) { e1[0] = 0; e1[1] = 1; }
        const float d = dot(e1, r);
        for (int i = 0; i < 3; i++) e1[i] -= d * r[i];
        normalize(e1);
        for (int i = 0; i < 3; i++) { ref_[i] = r[i]; e1_[i] = e1[i]; }
        e2_[0] = r[1] * e1[2] - r[2] * e1[1];
        e2_[1] = r[2] * e1[0] - r[0] * e1[2];
        e2_[2] = r[0] * e1[1] - r[1] * e1[0];
        has_ref_ = true;
        return true;
    }

    bool hasReference() const { return has_ref_; }
    void clearReference() { has_ref_ = false; }
    bool settled() const { return init_ && n_ >= settle_n_; }

    // Olvida todo (por ejemplo, al reiniciar el sensor: las primeras muestras vienen mal)
    void reset() { init_ = false; has_ref_ = false; n_ = 0; }

    // Grados respecto a la referencia; false si todavia no hay referencia
    bool angles(float *lado_deg, float *frente_deg) const
    {
        float g[3] = {g_[0], g_[1], g_[2]};
        if (!has_ref_ || !normalize(g)) return false;
        const float v = dot(g, ref_);
        *lado_deg = atan2f(dot(g, e1_), v) * 57.29578f;
        *frente_deg = atan2f(dot(g, e2_), v) * 57.29578f;
        return true;
    }

private:
    static float dot(const float *a, const float *b) { return a[0] * b[0] + a[1] * b[1] + a[2] * b[2]; }
    static bool normalize(float *v)
    {
        const float n = sqrtf(dot(v, v));
        if (n < 0.2f) return false;   // casi sin gravedad (caida libre): no hay direccion
        for (int i = 0; i < 3; i++) v[i] /= n;
        return true;
    }

    float alpha_;
    int settle_n_;
    int n_ = 0;
    bool init_ = false;
    bool has_ref_ = false;
    float g_[3] = {0, 0, 1};
    float ref_[3] = {0, 0, 1}, e1_[3] = {1, 0, 0}, e2_[3] = {0, 1, 0};
};

#endif
