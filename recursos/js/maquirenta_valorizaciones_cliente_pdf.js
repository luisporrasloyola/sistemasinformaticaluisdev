const button = document.getElementById('valuationClientPdf');

if (button) button.addEventListener('click', async () => {
    button.disabled = true;
    try {
        if (!window.PDFLib) await new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = new URL('../vendor/pdf-lib/pdf-lib.min.js', import.meta.url).href;
            script.onload = resolve;
            script.onerror = () => reject(new Error('No se pudo cargar el generador PDF.'));
            document.head.append(script);
        });
        const panel = document.getElementById('valuationPanel');
        const extraNames = [...panel.querySelectorAll('[data-extra-field-name]')].map(item => item.textContent.trim());
        const clientSelect = document.getElementById('valuationClient');
        const client = clientSelect?.selectedOptions[0];
        const clientName = clientSelect?.value ? client.textContent.trim() : '—';
        const clientRuc = clientSelect?.value ? (client.dataset.ruc || '—') : '—';
        const contact = clientSelect?.value ? ([client.dataset.contact, client.dataset.phone].filter(Boolean).join(' · ') || '—') : '—';
        const formatDate = value => /^\d{4}-\d{2}-\d{2}$/.test(value || '') ? value.split('-').reverse().join('/') : '—';
        const period = `${formatDate(panel.dataset.periodStart)} al ${formatDate(panel.dataset.periodEnd)}`;
        const headers = [...panel.querySelectorAll('[data-valuation-date]')];
        const allRows = [...panel.querySelectorAll('.valuation-equipment')];
        const sections = new Map();
        const visibleDayTotals = new Map();
        const cents = input => Math.round((Number(input?.value) || 0) * 100);
        for (const header of headers) {
            if (header.hidden) continue;
            const group = allRows.filter(row => row.dataset.group === header.dataset.valuationDate);
            const included = group.filter(row => row.querySelector('[data-counted]')?.checked);
            const shared = group.find(row => row.querySelector('[data-day-total]'));
            if (!included.length || !shared) continue;
            const supervisor = cents(shared.querySelector('[data-supervisor-cost]'));
            const discount = cents(shared.querySelector('[data-discount]'));
            const actualTotal = cents(shared.querySelector('[data-day-total]'));
            included.forEach(row => {
                if (row.hidden) return;
                visibleDayTotals.set(header.dataset.valuationDate, actualTotal);
                const key = `${row.dataset.site}|${row.dataset.equipment}`;
                if (!sections.has(key)) sections.set(key, {site: row.dataset.site, equipment: row.dataset.equipment, rows: []});
                const equipment = cents(row.querySelector('[data-equipment-cost]'));
                const mobilizationInput = row.querySelector('[data-mobilization]');
                const mobilization = mobilizationInput.value.trim() === '' ? null : cents(mobilizationInput);
                sections.get(key).rows.push({date: row.cells[2].textContent.trim(), mobilization, extras: [...row.querySelectorAll('[data-extra-field]')].map(input => input.value), hours: row.querySelector('[data-hours]').value, rate: row.querySelector('[data-equipment-rate]').value, supervisorRate: row.querySelector('[data-supervisor-rate]').value, equipment, supervisor, discount, total: actualTotal});
            });
        }
        if (!sections.size) throw new Error('No hay registros visibles y contabilizados para exportar.');
        const {PDFDocument, StandardFonts, rgb} = window.PDFLib;
        const pdf = await PDFDocument.create();
        const font = await pdf.embedFont(StandardFonts.Helvetica), bold = await pdf.embedFont(StandardFonts.HelveticaBold);
        const images = await Promise.all(['encabezado.png','piedepagina.png'].map(async name => {
            const response = await fetch(new URL(`../../img/${name}`, import.meta.url));
            if (!response.ok) throw new Error('No se pudieron cargar las imágenes del reporte.');
            return pdf.embedPng(await response.arrayBuffer());
        }));
        const width=595.28, height=841.89, margin=24, tableWidth=width-2*margin;
        const ink=rgb(0,0,0), border=rgb(.35,.35,.35), fill=rgb(.9,.9,.9);
        let page, y;
        const safe = value => String(value ?? '').replace(/[\r\n\t]+/g,' ').replace(/[^\x20-\xFF]/g,'-');
        const draw = (value,x,baseline,size=7,face=font) => page.drawText(safe(value),{x,y:baseline,size,font:face,color:ink});
        const money = amount => (amount/100).toLocaleString('es-PE',{minimumFractionDigits:2,maximumFractionDigits:2});
        const newPage = (first = false) => {
            page=pdf.addPage([width,height]);
            const [header,footer]=images, hh=width*header.height/header.width, fh=width*footer.height/footer.width;
            page.drawImage(header,{x:0,y:height-hh,width,height:hh});
            page.drawImage(footer,{x:0,y:0,width,height:fh});
            ['www.lifemaquinarias.com','Av. Nicolas Ayllon 2941 El Agustino'].forEach((text,i)=>draw(text,(width-font.widthOfTextAtSize(text,7.5))/2,fh+(i?5:16),7.5));
            y=height-hh-22;
            const title='ALQUILER DE EQUIPOS';
            draw(title,(width-bold.widthOfTextAtSize(title,11))/2,y,11,bold); y-=22;
            if (first) {
                page.drawRectangle({x:margin,y:y-48,width:tableWidth,height:48,borderColor:border,borderWidth:.6});
                page.drawLine({start:{x:margin+tableWidth*.6,y},end:{x:margin+tableWidth*.6,y:y-48},thickness:.5,color:border});
                ['Cliente:','RUC - Cliente:','Contacto:','Período:'].forEach((label,i)=>draw(label,margin+5,y-9-i*10,6,bold));
                [clientName,clientRuc,contact,period].forEach((value,i)=>draw(fit(value,tableWidth*.6-78,6),margin+72,y-9-i*10,6));
                draw('Proveedor:',margin+tableWidth*.6+5,y-9,6,bold);
                draw(fit('LIFE EQUIPOS INDUSTRIALES SAC',tableWidth*.4-55,6),margin+tableWidth*.6+50,y-9,6);
                draw('RUC:',margin+tableWidth*.6+5,y-25,6,bold);
                draw('20603633441',margin+tableWidth*.6+50,y-25,6);
                y-=56;
            }
        };
        const makeWidths=cols=>cols.map(v=>v*tableWidth/cols.reduce((a,b)=>a+b,0));
        const widths=makeWidths([55,75,75,...extraNames.map(() => 60),50,65,65,65,65,55,65]);
        const labels=['Fecha','Equipo','Movilización y desmovilización',...extraNames,'Horas de trabajo','Costo por hora del equipo','Costo hora supervisor + RT','Costo por día del equipo','Costo día supervisor + RT','Descuento','Total'];
        const fit = (value, max, size, face=font) => { let text=safe(value); while(text && face.widthOfTextAtSize(text,size)>max) text=text.slice(0,-1); return text; };
        const tableRow = (values, header=false, columnWidths=widths) => {
            const split = (value, max, size, face) => {
                const lines=[]; let line='';
                for (const word of safe(value).split(/\s+/)) {
                    const next=line ? line+' '+word : word;
                    if (line && face.widthOfTextAtSize(next,size)>max) { lines.push(line); line=word; }
                    else line=next;
                }
                if(line) lines.push(line);
                return lines.length ? lines : [''];
            };
            const face=header?bold:font, size=header?5.6:6.5;
            const lines=values.map((value,i)=>split(value,columnWidths[i]-6,size,face));
            const h=Math.max(20,Math.max(...lines.map(line=>line.length))*7+7);
            if(y-h<100) newPage();
            page.drawRectangle({x:margin,y:y-h,width:tableWidth,height:h,color:header?fill:rgb(.97,.97,.97),borderColor:border,borderWidth:.5});
            let x=margin;
            lines.forEach((items,i)=>{
                items.forEach((item,n)=>draw(fit(item,columnWidths[i]-6,size,face),x+3,y-9-n*7,size,face));
                x+=columnWidths[i];
                if(i<columnWidths.length-1) page.drawLine({start:{x,y},end:{x,y:y-h},thickness:.5,color:border});
            });
            y-=h;
        };
        newPage(true);
        for (const section of sections.values()) {
            if(y<170) newPage();
            draw('Central térmica: '+(section.site==='santa_rosa'?'Santa Rosa':'Ventanilla'),margin,y,8,bold); y-=13;
            draw('Equipo: '+safe(section.equipment),margin,y,8,bold); y-=10;
            tableRow(labels,true);
            let subtotal=0;
            for(const row of section.rows){
                if(y<125) { newPage(); draw('Central térmica: '+(section.site==='santa_rosa'?'Santa Rosa':'Ventanilla'),margin,y,8,bold); y-=13; draw('Equipo: '+safe(section.equipment),margin,y,8,bold); y-=10; tableRow(labels,true); }
                tableRow([row.date,section.equipment,row.mobilization === null ? '' : money(row.mobilization),...row.extras,row.hours,row.rate,row.supervisorRate,money(row.equipment),row.supervisor === null ? '' : money(row.supervisor),row.discount === null ? '' : money(row.discount),money(row.total)]);
                subtotal+=row.total;
            }
            y-=12;
            const subtotalText='Subtotal: S/ '+money(subtotal);
            draw(subtotalText,margin+tableWidth-bold.widthOfTextAtSize(safe(subtotalText),8)-3,y,8,bold); y-=22;
        }
        y-=14;
        const grand=[...visibleDayTotals.values()].reduce((sum, amount) => sum + amount, 0);
        if(y<110) newPage();
        const totalText='Total: S/ '+money(grand);
        draw(totalText,margin+tableWidth-bold.widthOfTextAtSize(safe(totalText),9)-3,y,9,bold);
        const bytes=await pdf.save(), url=URL.createObjectURL(new Blob([bytes],{type:'application/pdf'}));
        const link=document.createElement('a'); link.href=url; link.download=`valorizaciones_cliente_${button.dataset.site}.pdf`; link.click();
        setTimeout(()=>URL.revokeObjectURL(url),60000);
    } catch(error) { alert(error.message || 'No se pudo generar el PDF.'); }
    finally { button.disabled=false; }
});
