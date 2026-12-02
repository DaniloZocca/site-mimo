import React from 'react';
import { MascotEmoji } from '../components/ui/MascotEmoji';

/** Troca cada 🐮 de um texto pela vaquinha da logo. */
export const withMascot = (text) =>
  String(text)
    .split('🐮')
    .flatMap((part, index) =>
      index === 0 ? [part] : [<MascotEmoji key={`mascote-${index}`} />, part]
    );
