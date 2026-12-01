import React from 'react';

/**
 * Vaquinha da logo no lugar do emoji 🐮 (M-94). Decorativa: o leitor de tela pula.
 * Por padrão acompanha o tamanho do texto em volta (1.2em); passe `className` para um tamanho fixo.
 */
export const MascotEmoji = ({ className = 'w-[1.2em] h-[1.2em] -mt-[0.15em]' }) => (
  <img
    src="/assets/logo-mascot.png"
    alt=""
    aria-hidden="true"
    className={`inline-block object-contain align-middle shrink-0 ${className}`}
  />
);
