// The registration form's running total (register.js). Only for show - the amount that's charged is
// worked out on the server (event_checkout.php).
function shopping_cart_actions(itemName, itemCost, itemDesc, driver, action) {
    console.log('Starting shopping cart:' + localStorage.getItem('shopping_cart'));
    console.log("Adding ("+itemDesc+") : " + itemName + ' : ' + itemCost + ' : ' + driver);

    if (action == 'add') {
        cart_information = JSON.parse(localStorage.getItem('shopping_cart'))
        new_item = {"id" : itemName , "amount" : itemCost, "description" : itemDesc, "driver" : driver};
        cart_information.basket.push(new_item);
        localStorage.setItem('shopping_cart', JSON.stringify(cart_information))   
    } else {
        console.log('Remove a Item: ' + itemName);
        cart_information = JSON.parse(localStorage.getItem('shopping_cart'))
        const item_index = cart_information.basket.findIndex(item => item.id === itemName);
        console.log("Index value = " + item_index);

        cart_information.basket = cart_information.basket.filter(item => item.id !== itemName);
        localStorage.setItem('shopping_cart', JSON.stringify(cart_information))   
    }
    console.log('Ending shopping cart:' + localStorage.getItem('shopping_cart'));
}

function update_driver_totals(driver_number) {
    console.log('update_driver_totals ('+driver_number+') : Starting shopping cart:' + localStorage.getItem('shopping_cart'));
    let new_driver_cost = 0; 
    const cart_information = JSON.parse(localStorage.getItem('shopping_cart'));
    const filteredObject = cart_information.basket.filter(item => item.driver === driver_number);
    console.log ("Filtered Object list: " + JSON.stringify(filteredObject));
    const sumQuantity = filteredObject.reduce((accumulator, currentValue) => {
        return accumulator + parseInt(currentValue.amount);
    }, 0);
    console.log(driver_number + ' new total = ' + sumQuantity);
    $("#"+driver_number+"_cost").attr('total', sumQuantity);
    $("#"+driver_number+"_cost").html("$"+(sumQuantity/100).toFixed(2));
    $("#main_register_button").attr('reg_button_'+driver_number+'_total', sumQuantity);




}