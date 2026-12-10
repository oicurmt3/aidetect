<?php
declare(strict_types=1);

/**
 * Ready-made examples for the form. They exist so the tool can be tried
 * without hunting for text, and so the false-positive problem is visible:
 * the "human" sample should score low, the others high.
 */

function sample_choices(): array
{
    return [
        'ai' => ['label' => 'AI-style article', 'mode' => 'article'],
        'phrases' => ['label' => 'Phrase-heavy article', 'mode' => 'article'],
        'human' => ['label' => 'Human-written article', 'mode' => 'article'],
        'markdown' => ['label' => 'Markdown paste', 'mode' => 'article'],
        'comment' => ['label' => 'AI-style comment', 'mode' => 'comment'],
        'slop' => ['label' => 'LinkedIn slop', 'mode' => 'comment'],
        'summary' => ['label' => 'AI edit summary', 'mode' => 'summary'],
    ];
}

function sample_text(string $key): string
{
    return match ($key) {
        'ai' => <<<'TEXT'
Founded in 1987, the Riverside Community Arts Centre has become a pivotal institution in the region's cultural landscape. The centre serves as a vibrant hub for local artists, fostering creativity and providing a platform for emerging talent. Its restoration in 2019, funded by a $2.4 million grant from the state government, marked a significant milestone — not only preserving the building's heritage but also cementing its role as a cornerstone of community life. The centre boasts three galleries, a workshop space, and a small theatre. Its programmes — which include residencies, exhibitions, and youth workshops — reflect the broader movement towards accessible arts education. In 2023, the centre welcomed 48,000 visitors. In conclusion, the Riverside Community Arts Centre stands as a testament to the enduring power of community-driven cultural investment, underscoring its importance to the region and highlighting the vital role of the arts in shaping a more inclusive society.
TEXT,
        'human' => <<<'TEXT'
The Riverside Community Arts Centre opened in 1987 in a former butter factory on River Street. Its first exhibition was a show of local pottery; 300 people came. In 2019 the shire spent $2.4 million on a new roof, insulation and a lift, after a campaign that ran for six years. The centre now has three galleries and a 90-seat theatre. I volunteered there in 2021 and remember the place smelled of eucalyptus oil. Attendance was 48,000 in 2023, up from about 31,000 before the renovation. The old butter churns are still in the foyer, which nobody planned.
TEXT,
        'phrases' => <<<'TEXT'
Last year's discovery left an indelible mark on the field and continues to provide a valuable insight into consumer behaviour. For the team, it was a pivotal moment, and the results underscore the importance of patient investment. The report offers a comprehensive overview of the evidence and a nuanced understanding of the data, and it may mark a turning point for the industry.
TEXT,
        'markdown' => <<<'TEXT'
## Overview

**Key points:**

- **Efficiency**: AI tools streamline workflows and reduce costs.
- **Accessibility**: More people can use these tools than ever before.
- **Risk**: Misuse remains a serious concern.

AI has **transformed** the landscape of work — see [this report](https://example.com/report?utm_source=chatgpt.com).

### Challenges and Future Directions

Looking ahead, organisations must navigate the complexities of this evolving landscape while ensuring that innovation remains inclusive.
TEXT,
        'comment' => <<<'TEXT'
Thank you for your feedback. I have carefully reviewed the article and ensured that it adheres to Wikipedia's guidelines on neutrality and verifiability. The content was revised to improve clarity and flow while preserving the existing references and structure. If there are specific issues that need to be resolved, please point them out to me, and I will try to resolve them. I hope this helps!
TEXT,
        'slop' => <<<'TEXT'
I'm thrilled to announce that I've joined Acme as Head of Growth. Read that again.

I was fired. I was broke. Then I discovered this one weird trick.

No fluff, just value. Here are 7 lessons I learned about leadership, mindset, and hustle. Agree? 👇

#growth #mindset #hustle #leadership #success #motivation #entrepreneur #business
TEXT,
        'summary' => <<<'TEXT'
Revised the article to ensure it adheres to Wikipedia's guidelines, improving neutrality and verifiability while preserving existing references. Added sourced information and inline citations from reliable secondary sources. Addressed reviewer feedback.
TEXT,
        default => '',
    };
}
