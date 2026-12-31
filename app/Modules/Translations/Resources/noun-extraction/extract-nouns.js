import model from 'wink-eng-lite-web-model';
import winkNLP from 'wink-nlp';

const nlp = winkNLP(model);
const its = nlp.its;

function extractNouns(text) {
  if (!text || text.trim().length === 0) {
    return [];
  }

  const doc = nlp.readDoc(text);
  const nouns = [];

  doc.tokens().each((token) => {
    const pos = token.out(its.pos);
    if (pos === 'NOUN' || pos === 'PROPN') {
      const normalized = token.out(its.normal);
      if (normalized && normalized.length > 0) {
        nouns.push(normalized);
      }
    }
  });

  return [...new Set(nouns)];
}

const input = process.argv.slice(2).join(' ');

try {
  const nouns = extractNouns(input);
  process.stdout.write(JSON.stringify(nouns));
} catch {
  process.stdout.write('[]');
}
